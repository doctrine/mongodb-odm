<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB\Tests\Functional\Flush;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ODM\MongoDB\DocumentManager;
use Doctrine\ODM\MongoDB\DocumentsNeedRefreshException;
use Doctrine\ODM\MongoDB\LockException;
use Doctrine\ODM\MongoDB\Mapping\Attribute as ODM;
use Doctrine\ODM\MongoDB\Tests\BaseTestCase;
use Documents\Book;
use Documents\Chapter;
use Documents\ForumUser;
use Documents\Group;
use Documents\Message;
use Documents\Phonenumber;
use Documents\Strategy;
use Documents\User;
use Documents\VersionedUser;
use MongoDB\BSON\ObjectId;
use MongoDB\Client;
use MongoDB\Driver\Exception\BulkWriteException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Throwable;

/** That changes survive a failed flush, and how a conflicting one is recovered from */
class FlushRecoveryTest extends BaseTestCase
{
    protected static bool $allowsTransactions = false;

    public function testFailedClearOfAtomicCollectionIsSentAgain(): void
    {
        $book = new Book();
        $book->chapters->add(new Chapter('one'));
        $this->dm->persist($book);
        $this->dm->flush();

        $book->chapters->clear();
        $this->createFailPoint('update');
        $this->assertFlushFails();
        $this->dm->flush();

        self::assertSame(0, $this->countDocuments(Book::class, ['chapters.0' => ['$exists' => true]]));
    }

    public function testSetCollectionFailingAfterDocumentWriteIsSentAgain(): void
    {
        $strategy             = new Strategy();
        $strategy->id         = (string) new ObjectId();
        $strategy->messages[] = new Message('one');
        $this->dm->persist($strategy);

        // The upsert succeeds, the collection is set by a separate update
        $this->createFailPoint('update', skip: 1);
        $this->assertFlushFails();
        $this->disableFailPoints();
        $this->dm->flush();

        self::assertSame(1, $this->countDocuments(Strategy::class, ['messages' => ['$size' => 1]]));
    }

    public function testRemovingDocumentInsertedWithUnknownOutcomeDeletesIt(): void
    {
        $user           = new ForumUser();
        $user->username = 'alcaeus';
        $this->dm->persist($user);

        $this->failWithWriteConcernError('insert');
        $this->assertFlushFails();

        $this->dm->remove($user);
        $this->dm->flush();

        self::assertSame(0, $this->countDocuments(ForumUser::class));
        self::assertFalse($this->dm->contains($user));
    }

    /** @return iterable<string, array{bool}> */
    public static function provideWhetherInsertWasApplied(): iterable
    {
        yield 'applied' => [true];
        yield 'not applied' => [false];
    }

    #[DataProvider('provideWhetherInsertWasApplied')]
    public function testRemovingVersionedDocumentWithUnknownInsertOutcome(bool $applied): void
    {
        $user = new VersionedUser();
        $user->setUsername('alcaeus');
        $this->dm->persist($user);

        if ($applied) {
            $this->failWithWriteConcernError('insert');
        } else {
            $this->createFailPoint('insert', times: 2, closeConnection: true);
        }

        $this->assertFlushFails();
        $this->disableFailPoints();

        $this->dm->remove($user);
        $this->dm->flush();

        self::assertSame(0, $this->countDocuments(VersionedUser::class));
    }

    public function testChangesMadeBeforeRetryingAreWrittenWithThoseThatFailed(): void
    {
        $user = $this->persistVersionedUser();
        $user->setUsername('jmikola');
        $user->setCount(1);
        $user->getPhonenumbers()->add(new Phonenumber('1'));

        $this->createFailPoint('update');
        $this->assertFlushFails();

        $user->setCount(2);
        $user->getPhonenumbers()->add(new Phonenumber('2'));
        $this->dm->flush();

        self::assertSame(1, $this->countDocuments(VersionedUser::class, ['username' => 'jmikola', 'count' => 2, 'phonenumbers' => ['$size' => 2]]));
    }

    public function testRefreshAfterConflictDiscardsPendingCollectionWrites(): void
    {
        $user = $this->persistVersionedUser();

        $this->changeConcurrently();
        $user->getPhonenumbers()->add(new Phonenumber('1'));
        $this->assertFlushFails(LockException::class);

        $this->dm->refresh($user);
        $this->dm->flush();

        self::assertSame(0, $this->countDocuments(VersionedUser::class, ['phonenumbers' => ['$exists' => true]]));

        $user->getPhonenumbers()->add(new Phonenumber('1'));
        $this->dm->flush();

        self::assertSame(1, $this->countDocuments(VersionedUser::class, ['phonenumbers' => ['$size' => 1]]));
    }

    public function testUnappliedVersionedUpdateWithUnknownOutcomeIsSentAgain(): void
    {
        $user = $this->persistVersionedUser();
        $user->setUsername('jmikola');
        $user->getPhonenumbers()->add(new Phonenumber('1'));

        $this->createFailPoint('update', times: 2, closeConnection: true);
        $this->assertFlushFails();
        $this->disableFailPoints();
        $this->dm->flush();

        self::assertSame(1, $this->countDocuments(VersionedUser::class, ['username' => 'jmikola', 'version' => 2, 'phonenumbers' => ['$size' => 1]]));
    }

    public function testAppliedVersionedUpdateWithUnknownOutcomeConflictsInsteadOfRepeating(): void
    {
        $user = $this->persistVersionedUser();
        $user->setUsername('jmikola');
        $user->setCount(5);

        $this->failWithWriteConcernError('update');
        $this->assertFlushFails();
        $this->assertFlushFails(LockException::class);

        self::assertSame(1, $this->countDocuments(VersionedUser::class, ['count' => 5, 'version' => 2]));

        $this->dm->refresh($user);
        $this->dm->flush();

        self::assertSame(1, $this->countDocuments(VersionedUser::class, ['count' => 5, 'version' => 2]));
    }

    public function testVersionedUpdateWithUnknownCommitResultIsSentAgain(): void
    {
        $this->skipTestIfNoTransactionSupport();

        $user = $this->persistVersionedUser();
        $user->setUsername('jmikola');

        $this->createFailPoint('commitTransaction', errorCode: 50, errorLabels: ['UnknownTransactionCommitResult']);

        try {
            $this->dm->flush(['withTransaction' => true]);
            self::fail('Expected exception when flushing');
        } catch (Throwable $e) {
            self::assertNotInstanceOf(DocumentsNeedRefreshException::class, $e);
        }

        // The fail point leaves the transaction open, unlike an actual failure
        $this->dm->getClient()->selectDatabase('admin')->command(['killAllSessions' => []]);

        $this->dm->flush();

        self::assertSame(1, $this->countDocuments(VersionedUser::class, ['username' => 'jmikola', 'version' => 2]));
    }

    public function testAppliedVersionedDeletionWithUnknownOutcomeCompletes(): void
    {
        $user = $this->persistVersionedUser();
        $this->dm->remove($user);

        $this->failWithWriteConcernError('delete');
        $this->assertFlushFails();
        $this->dm->flush();

        self::assertSame(0, $this->countDocuments(VersionedUser::class));
        self::assertFalse($this->dm->contains($user));
    }

    public function testVersionedDeletionWithUnknownCommitResultCompletes(): void
    {
        $this->skipTestIfNoTransactionSupport();

        $user = $this->persistVersionedUser();
        $this->dm->remove($user);
        $this->createFailPoint('commitTransaction', errorCode: 50, errorLabels: ['UnknownTransactionCommitResult']);

        try {
            $this->dm->flush(['withTransaction' => true]);
            self::fail('Expected exception when flushing');
        } catch (Throwable $e) {
            self::assertNotInstanceOf(LockException::class, $e);
        }

        // The fail point leaves the transaction open, unlike an actual failure
        $this->dm->getClient()->selectDatabase('admin')->command(['killAllSessions' => []]);
        // Stands in for the transaction having been committed after all
        $this->dm->getDocumentCollection(VersionedUser::class)->deleteMany([]);

        $this->dm->flush();

        self::assertFalse($this->dm->contains($user));
    }

    public function testRefreshKeepsPendingUpsertWithoutFailedFlush(): void
    {
        $id = (string) new ObjectId();
        $this->dm->getDocumentCollection(ForumUser::class)->insertOne(['_id' => new ObjectId($id), 'username' => 'alcaeus']);

        $user     = new ForumUser();
        $user->id = new ObjectId($id);
        $this->dm->persist($user);
        $this->dm->refresh($user);

        self::assertTrue($this->dm->getUnitOfWork()->isScheduledForUpsert($user));
    }

    public function testOrphanRemovalsFailingPartwayAreSentAgain(): void
    {
        $first  = new OrphanOwner();
        $second = new OrphanOwner();

        $first->child  = new ForumUser();
        $second->child = new ForumUser();
        $this->dm->persist($first);
        $this->dm->persist($second);
        $this->dm->flush();

        $first->child  = null;
        $second->child = null;
        $this->createFailPoint('delete', skip: 1);
        $this->assertFlushFails();
        $this->disableFailPoints();
        $this->dm->flush();

        self::assertSame(0, $this->countDocuments(ForumUser::class));
    }

    #[TestWith(['update'])]
    #[TestWith(['upsert'])]
    public function testOverwritingWriteWithUnknownOutcomeIsSentAgain(string $operation): void
    {
        $user           = new ForumUser();
        $user->username = 'alcaeus';

        if ($operation === 'upsert') {
            $user->id = new ObjectId();
        }

        $this->dm->persist($user);

        if ($operation === 'update') {
            $this->dm->flush();
            $user->username = 'jmikola';
        }

        $this->failWithWriteConcernError('update');
        $this->assertFlushFails();
        $this->dm->flush();

        self::assertSame(1, $this->countDocuments(ForumUser::class, ['username' => $user->username]));
    }

    public function testAdditionToSetWithUnknownOutcomeIsSentAgain(): void
    {
        $user = new User();
        $user->setUsername('alcaeus');
        $user->setUniqueGroups(new ArrayCollection([new Group('admins')]));
        $this->dm->persist($user);
        $this->dm->flush();

        $user->addUniqueGroup(new Group('users'));

        $this->failWithWriteConcernError('update');
        $this->assertFlushFails();
        $this->dm->flush();

        self::assertSame(1, $this->countDocuments(User::class, ['uniqueGroups' => ['$size' => 2]]));
    }

    public function testUpdateOfLockableDocumentWithUnknownOutcomeRequiresRefresh(): void
    {
        $document       = new LockableDocument();
        $document->name = 'alcaeus';
        $this->dm->persist($document);
        $this->dm->flush();

        $document->name = 'jmikola';

        $this->failWithWriteConcernError('update');
        $this->assertFlushFails();
        $this->assertFlushFails(DocumentsNeedRefreshException::class);
    }

    /** A single host ensures that fail points target the server receiving the writes */
    protected static function createTestDocumentManager(): DocumentManager
    {
        $client = new Client(self::getUri(false), [], ['typeMap' => ['root' => 'array', 'document' => 'array']]);

        return DocumentManager::create($client, static::getConfiguration());
    }

    private function persistVersionedUser(): VersionedUser
    {
        $user = new VersionedUser();
        $user->setUsername('alcaeus');
        $this->dm->persist($user);
        $this->dm->flush();

        return $user;
    }

    private function changeConcurrently(): void
    {
        $this->dm->getDocumentCollection(VersionedUser::class)->updateOne([], ['$inc' => ['version' => 1]]);
    }

    private function failWithWriteConcernError(string $command): void
    {
        // The write is applied, but the server reports that it may not last
        $this->createFailPoint($command, writeConcernError: true);
    }

    /** @param class-string<Throwable> $expected */
    private function assertFlushFails(string $expected = BulkWriteException::class): void
    {
        try {
            $this->dm->flush();
        } catch (Throwable $e) {
            self::assertInstanceOf($expected, $e);

            return;
        }

        self::fail('Expected exception when flushing');
    }

    /**
     * @param class-string         $class
     * @param array<string, mixed> $filter
     */
    private function countDocuments(string $class, array $filter = []): int
    {
        return $this->dm->getDocumentCollection($class)->countDocuments($filter);
    }
}

#[ODM\Document]
class LockableDocument
{
    #[ODM\Id]
    public ?string $id = null;

    #[ODM\Field]
    public ?string $name = null;

    #[ODM\Lock]
    #[ODM\Field(type: 'int')]
    public ?int $lock = null;
}

#[ODM\Document]
class OrphanOwner
{
    #[ODM\Id]
    public ?string $id = null;

    #[ODM\ReferenceOne(targetDocument: ForumUser::class, cascade: ['persist'], orphanRemoval: true)]
    public ?ForumUser $child = null;
}
