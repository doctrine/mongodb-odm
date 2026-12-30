<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB\Tests\Functional\Flush;

use Doctrine\ODM\MongoDB\Configuration;
use Doctrine\ODM\MongoDB\DocumentsNeedRefreshException;
use Documents\Book;
use Documents\Chapter;
use Documents\ForumUser;
use Documents\FriendUser;
use Documents\Phonenumber;
use Documents\User;
use Documents\VersionedUser;
use MongoDB\BSON\ObjectId;
use MongoDB\Driver\Exception\BulkWriteException;
use MongoDB\Driver\Exception\RuntimeException;
use MongoDB\Driver\Monitoring\CommandFailedEvent;
use MongoDB\Driver\Monitoring\CommandStartedEvent;
use MongoDB\Driver\Monitoring\CommandSubscriber;
use MongoDB\Driver\Monitoring\CommandSucceededEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

class TransactionalFlushFailureTest extends FlushFailureTestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $this->skipTestIfNoTransactionSupport();
    }

    /**
     * A fail point on commitTransaction rejects the command without ending the
     * transaction, which a server reporting a real error would have aborted. Its
     * locks would block later writes, so the server session is killed.
     */
    protected function assertFlushFails(string $expected = BulkWriteException::class): Throwable
    {
        $subscriber = new class implements CommandSubscriber {
            /** @var list<object> */
            public array $sessionIds = [];

            public function commandStarted(CommandStartedEvent $event): void
            {
                if ($event->getCommandName() !== 'commitTransaction') {
                    return;
                }

                $this->sessionIds[] = $event->getCommand()->lsid;
            }

            public function commandSucceeded(CommandSucceededEvent $event): void
            {
            }

            public function commandFailed(CommandFailedEvent $event): void
            {
            }
        };

        $manager = $this->dm->getClient()->getManager();
        $manager->addSubscriber($subscriber);

        try {
            return parent::assertFlushFails($expected);
        } finally {
            $manager->removeSubscriber($subscriber);

            if ($subscriber->sessionIds !== []) {
                $this->dm->getClient()->getDatabase('admin')->command(['killSessions' => $subscriber->sessionIds]);
            }
        }
    }

    public function testDuplicateKeyErrorRollsBackAllInserts(): void
    {
        $this->dm->getDocumentCollection(ForumUser::class)->createIndex(['username' => 1], ['unique' => true]);

        $duplicate = $this->createForumUser('alcaeus');
        $this->dm->persist($this->createForumUser('alcaeus'));
        $this->dm->persist($duplicate);
        $this->dm->persist($this->createForumUser('jmikola'));

        $this->assertFlushFails();

        self::assertSame(0, $this->countDocuments(ForumUser::class));

        $duplicate->username = 'GromNaN';
        $this->dm->flush();

        self::assertSame(3, $this->countDocuments(ForumUser::class));
        $this->assertNothingLeftToFlush();
    }

    #[DataProvider('provideWriteCommands')]
    public function testTransientWriteErrorIsRetried(string $command): void
    {
        $updated = $this->createForumUser('alcaeus');
        $removed = $this->createForumUser('jmikola');
        $this->dm->persist($updated);
        $this->dm->persist($removed);
        $this->dm->flush();

        $updated->username = 'malarzm';
        $this->dm->remove($removed);
        $this->dm->persist($this->createForumUser('GromNaN'));

        $this->createFailPoint($command, transient: true);
        $this->dm->flush();

        self::assertSame(2, $this->countDocuments(ForumUser::class));
        self::assertSame(1, $this->countDocuments(ForumUser::class, ['username' => 'malarzm']));
        self::assertSame(1, $this->countDocuments(ForumUser::class, ['username' => 'GromNaN']));
        $this->assertNothingLeftToFlush();
    }

    /** @return iterable<string, array{string}> */
    public static function provideWriteCommands(): iterable
    {
        yield 'insert' => ['insert'];
        yield 'update' => ['update'];
        yield 'delete' => ['delete'];
    }

    public function testRepeatedTransientWriteErrorFailsTheFlush(): void
    {
        $this->dm->persist($this->createForumUser('alcaeus'));
        $this->dm->persist(new FriendUser('GromNaN'));

        $this->createFailPoint('insert', transient: true, times: 2);
        $this->assertFlushFails();

        self::assertSame(0, $this->countDocuments(ForumUser::class));
        self::assertSame(0, $this->countDocuments(FriendUser::class));

        $this->dm->flush();

        self::assertSame(1, $this->countDocuments(ForumUser::class));
        self::assertSame(1, $this->countDocuments(FriendUser::class));
        $this->assertNothingLeftToFlush();
    }

    public function testTransientUpsertErrorIsRetried(): void
    {
        $user     = $this->createForumUser('alcaeus');
        $user->id = new ObjectId();

        $this->dm->persist($user);

        $this->createFailPoint('update', transient: true);
        $this->dm->flush();

        self::assertSame(1, $this->countDocuments(ForumUser::class, ['username' => 'alcaeus']));
        $this->assertNothingLeftToFlush();
    }

    public function testTransientErrorOnNewEmbeddedDocumentIsRetried(): void
    {
        $user = new User();
        $user->setUsername('alcaeus');
        $this->dm->persist($user);
        $this->dm->flush();

        $user->setAddress($this->createAddress('Olching'));

        $this->createFailPoint('update', transient: true);
        $this->dm->flush();

        self::assertSame(1, $this->countDocuments(User::class, ['address.city' => 'Olching']));
        $this->assertNothingLeftToFlush();
    }

    public function testTransientErrorOnChangedEmbeddedDocumentIsRetried(): void
    {
        $address = $this->createAddress('Olching');
        $user    = new User();
        $user->setUsername('alcaeus');
        $user->setAddress($address);
        $this->dm->persist($user);
        $this->dm->flush();

        $address->setCity('Munich');

        $this->createFailPoint('update', transient: true);
        $this->dm->flush();

        self::assertSame(1, $this->countDocuments(User::class, ['address.city' => 'Munich']));
        $this->assertNothingLeftToFlush();
    }

    public function testTransientErrorOnRemovedEmbeddedDocumentIsRetried(): void
    {
        $address = $this->createAddress('Olching');
        $user    = new User();
        $user->setUsername('alcaeus');
        $user->setAddress($address);
        $this->dm->persist($user);
        $this->dm->flush();

        $user->removeAddress();

        $this->createFailPoint('update', transient: true);
        $this->dm->flush();

        self::assertSame(1, $this->countDocuments(User::class, ['address' => ['$exists' => false]]));
        $this->assertNothingLeftToFlush();
    }

    public function testTransientErrorPreservesCollectionChangesets(): void
    {
        // Create a dummy user so that we later have a user to remove
        $fooUser = new User();
        $fooUser->setUsername('foo');
        $this->dm->persist($fooUser);
        $this->dm->flush();

        // Create a new user with a collection update
        $alcaeus = new User();
        // Set an identifier to force an upsert, which causes separate queries
        // for collection updates
        $alcaeus->setId(new ObjectId());
        $alcaeus->setUsername('alcaeus');
        $alcaeus->getPhonenumbers()->add(new Phonenumber('12345'));
        $this->dm->persist($alcaeus);

        // Remove fooUser and create a transient failpoint to force the deletion
        // to fail. This exposes the issue with collections
        $this->dm->remove($fooUser);
        $this->createFailPoint('delete', transient: true);

        $this->dm->flush();

        $this->dm->clear();
        $check = $this->dm->find(User::class, $alcaeus->getId());
        self::assertNotNull($check);
        self::assertCount(1, $check->getPhonenumbers());
    }

    public function testTransientCommitTransactionErrorIsRetried(): void
    {
        $user           = new ForumUser();
        $user->username = 'alcaeus';
        $this->dm->persist($user);

        // A single transient error on commitTransaction restarts the transaction
        // (re-running the callback) and succeeds on the second attempt.
        $this->createFailPoint('commitTransaction', transient: true);

        $this->dm->flush();

        self::assertSame(
            1,
            $this->dm->getDocumentCollection(ForumUser::class)->countDocuments(),
        );
    }

    public function testUnknownTransactionCommitResultIsRetried(): void
    {
        $user           = new ForumUser();
        $user->username = 'alcaeus';
        $this->dm->persist($user);

        // A single UnknownTransactionCommitResult error retries the commitTransaction
        // command itself, without re-running the callback.
        $this->createFailPoint('commitTransaction', errorLabels: ['UnknownTransactionCommitResult']);

        $this->dm->flush();

        self::assertSame(
            1,
            $this->dm->getDocumentCollection(ForumUser::class)->countDocuments(),
        );
    }

    public function testMultipleTransientCommitTransactionErrorsExhaustRetries(): void
    {
        $user           = new ForumUser();
        $user->username = 'alcaeus';
        $this->dm->persist($user);

        // Two transient errors on commitTransaction exhaust the retry budget: the
        // callback is re-run once, fails transiently again, and the exception propagates.
        $this->createFailPoint('commitTransaction', transient: true, times: 2);

        $this->assertFlushFails(RuntimeException::class);

        self::assertSame(
            0,
            $this->dm->getDocumentCollection(ForumUser::class)->countDocuments(),
        );

        $this->dm->flush();

        self::assertSame(1, $this->countDocuments(ForumUser::class));
    }

    public function testMaxTimeMSExpiredDuringCommitIsNotRetried(): void
    {
        $user           = new ForumUser();
        $user->username = 'alcaeus';
        $this->dm->persist($user);

        // Even though it carries the UnknownTransactionCommitResult label, error
        // code 50 (MaxTimeMSExpired) must not be retried.
        $this->createFailPoint(
            'commitTransaction',
            errorCode: 50,
            errorLabels: ['UnknownTransactionCommitResult'],
        );

        self::assertSame(50, $this->assertFlushFails(RuntimeException::class)->getCode());

        self::assertSame(
            0,
            $this->dm->getDocumentCollection(ForumUser::class)->countDocuments(),
        );

        // The commit result is unknown, so the database has to be asked first
        $this->assertFlushFails(DocumentsNeedRefreshException::class);
        $this->dm->refresh($user);
        $this->dm->flush();

        self::assertSame(1, $this->countDocuments(ForumUser::class));
    }

    public function testTransientCommitTransactionErrorOnVersionedUpdateIsRetried(): void
    {
        $user = new VersionedUser();
        $user->setUsername('alcaeus');
        $this->dm->persist($user);
        $this->dm->flush();

        $user->setUsername('jmikola');

        // The update succeeds on the first attempt, so the retry has to expect the same version again
        $this->createFailPoint('commitTransaction', transient: true);

        $this->dm->flush();

        self::assertSame(2, $user->getVersion());
        self::assertSame(
            1,
            $this->dm->getDocumentCollection(VersionedUser::class)->countDocuments(['username' => 'jmikola', 'version' => 2]),
        );
    }

    public function testFailedCommitTransactionKeepsDeletedDocumentManaged(): void
    {
        $user           = new ForumUser();
        $user->username = 'alcaeus';
        $this->dm->persist($user);
        $this->dm->flush();

        $this->dm->remove($user);

        $this->createFailPoint('commitTransaction', transient: true, times: 2);

        $this->assertFlushFails(RuntimeException::class);

        self::assertSame(1, $this->dm->getDocumentCollection(ForumUser::class)->countDocuments());
        self::assertSame($user, $this->dm->find(ForumUser::class, $user->id));

        $this->dm->flush();

        self::assertSame(0, $this->countDocuments(ForumUser::class));
    }

    public function testTransientCommitTransactionErrorOnDeleteIsRetried(): void
    {
        $user           = new ForumUser();
        $user->username = 'alcaeus';
        $this->dm->persist($user);
        $this->dm->flush();

        $this->dm->remove($user);

        $this->createFailPoint('commitTransaction', transient: true);

        $this->dm->flush();

        self::assertSame(0, $this->dm->getDocumentCollection(ForumUser::class)->countDocuments());
        self::assertFalse($this->dm->contains($user));
    }

    public function testTransientCommitTransactionErrorOnVersionedCollectionUpdateIsRetried(): void
    {
        $user = new VersionedUser();
        $user->setUsername('alcaeus');
        $this->dm->persist($user);
        $this->dm->flush();

        // The collection is written by a separate query, which has to expect the new version
        $user->getPhonenumbers()->add(new Phonenumber('12345'));

        $this->createFailPoint('commitTransaction', transient: true);

        $this->dm->flush();

        self::assertSame(2, $user->getVersion());
        self::assertSame(
            1,
            $this->dm->getDocumentCollection(VersionedUser::class)->countDocuments(['version' => 2, 'phonenumbers' => ['$size' => 1]]),
        );
    }

    public function testFailedCommitTransactionRestoresInitialVersion(): void
    {
        $inserted = new VersionedUser();
        $inserted->setUsername('alcaeus');
        $this->dm->persist($inserted);

        $upserted = new VersionedUser();
        $upserted->setId(new ObjectId());
        $upserted->setUsername('jmikola');
        $this->dm->persist($upserted);

        $this->createFailPoint('commitTransaction', transient: true, times: 2);

        $this->assertFlushFails(RuntimeException::class);

        self::assertNull($inserted->getVersion());
        self::assertNull($upserted->getVersion());
    }

    public function testTransientCommitTransactionErrorOnAtomicCollectionRemovalIsRetried(): void
    {
        $book = new Book();
        $book->chapters->add(new Chapter('Introduction'));
        $this->dm->persist($book);
        $this->dm->flush();

        $book->chapters->clear();

        $this->createFailPoint('commitTransaction', transient: true);

        $this->dm->flush();

        self::assertSame(
            0,
            $this->dm->getDocumentCollection(Book::class)->countDocuments(['chapters' => ['$exists' => true]]),
        );
    }

    public function testTransientCommitTransactionErrorOnAtomicCollectionUpdateIsRetried(): void
    {
        $book = new Book();
        $book->chapters->add(new Chapter('Introduction'));
        $this->dm->persist($book);
        $this->dm->flush();

        $book->chapters->add(new Chapter('Conclusion'));

        $this->createFailPoint('commitTransaction', transient: true);

        $this->dm->flush();

        self::assertSame(
            1,
            $this->dm->getDocumentCollection(Book::class)->countDocuments(['chapters' => ['$size' => 2]]),
        );
    }

    public function testNextFlushAfterFailedCommitAppliesEveryChangeOnce(): void
    {
        $updated = new User();
        $updated->setUsername('alcaeus');
        $removed = new User();
        $removed->setUsername('jmikola');
        $this->dm->persist($updated);
        $this->dm->persist($removed);
        $this->dm->flush();

        $updated->setCount(5);
        $updated->getPhonenumbers()->add(new Phonenumber('12345'));
        $this->dm->remove($removed);

        $inserted = new User();
        $inserted->setUsername('GromNaN');
        $this->dm->persist($inserted);

        $upserted = new User();
        $upserted->setId(new ObjectId());
        $upserted->setUsername('malarzm');
        $upserted->setCount(5);
        $this->dm->persist($upserted);

        $this->createFailPoint('commitTransaction', transient: true, times: 2);
        $this->assertFlushFails(RuntimeException::class);

        self::assertSame(2, $this->countDocuments(User::class));

        $this->dm->flush();

        self::assertSame(3, $this->countDocuments(User::class));
        self::assertSame(0, $this->countDocuments(User::class, ['username' => 'jmikola']));
        self::assertSame(1, $this->countDocuments(User::class, ['username' => 'alcaeus', 'count' => 5, 'phonenumbers' => ['$size' => 1]]));
        self::assertSame(1, $this->countDocuments(User::class, ['username' => 'GromNaN']));
        self::assertSame(1, $this->countDocuments(User::class, ['username' => 'malarzm', 'count' => 5]));
        $this->assertNothingLeftToFlush();
    }

    public function testNextFlushAfterFailedCommitWritesVersionedDocument(): void
    {
        $user = new VersionedUser();
        $user->setUsername('alcaeus');
        $this->dm->persist($user);
        $this->dm->flush();

        $user->setUsername('jmikola');
        $user->getPhonenumbers()->add(new Phonenumber('12345'));

        $this->createFailPoint('commitTransaction', transient: true, times: 2);
        $this->assertFlushFails(RuntimeException::class);

        self::assertSame(1, $user->getVersion());

        $this->dm->flush();

        self::assertSame(2, $user->getVersion());
        self::assertSame(1, $this->countDocuments(VersionedUser::class, ['username' => 'jmikola', 'version' => 2, 'phonenumbers' => ['$size' => 1]]));
        $this->assertNothingLeftToFlush();
    }

    public function testUnknownCommitResultIsRetriedWithoutRepeatingWrites(): void
    {
        $user = new User();
        $user->setUsername('alcaeus');
        $this->dm->persist($user);
        $this->dm->flush();

        $user->setCount(5);

        $this->createFailPoint('commitTransaction', errorLabels: ['UnknownTransactionCommitResult']);
        $this->dm->flush();

        self::assertSame(1, $this->countDocuments(User::class, ['count' => 5]));
        $this->assertNothingLeftToFlush();
    }

    protected static function getConfiguration(): Configuration
    {
        $configuration = parent::getConfiguration();
        $configuration->setUseTransactionalFlush(true);

        return $configuration;
    }
}
