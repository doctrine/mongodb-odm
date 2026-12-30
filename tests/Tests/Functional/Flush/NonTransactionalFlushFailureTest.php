<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB\Tests\Functional\Flush;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ODM\MongoDB\DocumentsNeedRefreshException;
use Doctrine\ODM\MongoDB\LockException;
use Documents\ForumUser;
use Documents\Group;
use Documents\Phonenumber;
use Documents\User;
use Documents\VersionedUser;
use MongoDB\BSON\ObjectId;
use MongoDB\Driver\Command;
use MongoDB\Driver\Exception\BulkWriteException;

/**
 * Without a transaction, writes made before the failing one stay in the
 * database, so the next flush must not send them again.
 */
class NonTransactionalFlushFailureTest extends FlushFailureTestCase
{
    protected static bool $allowsTransactions = false;

    public function testPartiallyFailedInsertIsCompletedByNextFlush(): void
    {
        $this->dm->getDocumentCollection(ForumUser::class)->createIndex(['username' => 1], ['unique' => true]);

        $duplicate = $this->createForumUser('alcaeus');
        $this->dm->persist($this->createForumUser('alcaeus'));
        $this->dm->persist($duplicate);
        $this->dm->persist($this->createForumUser('jmikola'));

        $this->assertFlushFails();

        // Inserts are ordered: the first was written, the remaining ones were not
        self::assertSame(1, $this->countDocuments(ForumUser::class));

        $duplicate->username = 'GromNaN';
        $this->dm->flush();

        self::assertSame(3, $this->countDocuments(ForumUser::class));
        $this->assertNothingLeftToFlush();
    }

    public function testPartiallyFailedUnorderedInsertIsCompletedByNextFlush(): void
    {
        $this->dm->getDocumentCollection(ForumUser::class)->createIndex(['username' => 1], ['unique' => true]);

        $duplicate = $this->createForumUser('alcaeus');
        $this->dm->persist($this->createForumUser('alcaeus'));
        $this->dm->persist($duplicate);
        $this->dm->persist($this->createForumUser('jmikola'));

        try {
            $this->dm->flush(['ordered' => false]);
            self::fail('Expected exception when flushing');
        } catch (BulkWriteException) {
        }

        self::assertSame(2, $this->countDocuments(ForumUser::class));

        $duplicate->username = 'GromNaN';
        $this->dm->flush();

        self::assertSame(3, $this->countDocuments(ForumUser::class));
        $this->assertNothingLeftToFlush();
    }

    public function testPartiallyFailedInsertWithEmbeddedDocumentIsCompletedByNextFlush(): void
    {
        $this->dm->getDocumentCollection(User::class)->createIndex(['username' => 1], ['unique' => true]);

        $users = [];
        foreach ([0, 1] as $key) {
            $users[$key] = new User();
            $users[$key]->setUsername('alcaeus');
            $users[$key]->setAddress($this->createAddress('Olching'));
            $this->dm->persist($users[$key]);
        }

        $this->assertFlushFails();

        self::assertSame(1, $this->countDocuments(User::class, ['address.city' => 'Olching']));

        $users[1]->setUsername('jmikola');
        $this->dm->flush();

        self::assertSame(2, $this->countDocuments(User::class, ['address.city' => 'Olching']));
        $this->assertNothingLeftToFlush();
    }

    public function testPartiallyFailedUpdateIsCompletedByNextFlush(): void
    {
        [$first, $second] = $this->persistUsers('alcaeus', 'jmikola');

        $first->setCount(5);
        $second->setCount(5);

        $this->createFailPoint('update', skip: 1);
        $this->assertFlushFails();
        $this->disableFailPoints();

        self::assertSame(1, $this->countDocuments(User::class, ['count' => 5]));

        $this->dm->flush();

        self::assertSame(2, $this->countDocuments(User::class, ['count' => 5]));
        $this->assertNothingLeftToFlush();
    }

    public function testPartiallyFailedUpsertIsCompletedByNextFlush(): void
    {
        foreach (['alcaeus', 'jmikola'] as $username) {
            $user = new User();
            $user->setId(new ObjectId());
            $user->setUsername($username);
            $user->setCount(5);
            $this->dm->persist($user);
        }

        $this->createFailPoint('update', skip: 1);
        $this->assertFlushFails();
        $this->disableFailPoints();

        self::assertSame(1, $this->countDocuments(User::class));

        $this->dm->flush();

        self::assertSame(2, $this->countDocuments(User::class, ['count' => 5]));
        $this->assertNothingLeftToFlush();
    }

    public function testPartiallyFailedDeleteIsCompletedByNextFlush(): void
    {
        [$first, $second] = $this->persistUsers('alcaeus', 'jmikola');

        $this->dm->remove($first);
        $this->dm->remove($second);

        $this->createFailPoint('delete', skip: 1);
        $this->assertFlushFails();
        $this->disableFailPoints();

        self::assertSame(1, $this->countDocuments(User::class));
        self::assertFalse($this->dm->contains($first));

        $this->dm->flush();

        self::assertSame(0, $this->countDocuments(User::class));
        $this->assertNothingLeftToFlush();
    }

    public function testFailedCollectionWriteAfterUpdateIsCompletedByNextFlush(): void
    {
        [$user] = $this->persistUsers('alcaeus');

        $user->setCount(5);
        $user->getPhonenumbers()->add(new Phonenumber('12345'));

        // The first update writes the document, the second one the collection
        $this->createFailPoint('update', skip: 1);
        $this->assertFlushFails();
        $this->disableFailPoints();

        self::assertSame(1, $this->countDocuments(User::class, ['count' => 5]));
        self::assertSame(0, $this->countDocuments(User::class, ['phonenumbers' => ['$exists' => true]]));

        $this->dm->flush();

        self::assertSame(1, $this->countDocuments(User::class, ['count' => 5, 'phonenumbers' => ['$size' => 1]]));
        $this->assertNothingLeftToFlush();
    }

    public function testFailedCollectionWriteAfterUpsertIsCompletedByNextFlush(): void
    {
        $user = new User();
        $user->setId(new ObjectId());
        $user->setUsername('alcaeus');
        $user->getPhonenumbers()->add(new Phonenumber('12345'));
        $this->dm->persist($user);

        $this->createFailPoint('update', skip: 1);
        $this->assertFlushFails();
        $this->disableFailPoints();

        $this->dm->flush();

        self::assertSame(1, $this->countDocuments(User::class, ['phonenumbers' => ['$size' => 1]]));
        $this->assertNothingLeftToFlush();
    }

    public function testFailedCollectionWriteAfterInsertIsCompletedByNextFlush(): void
    {
        $user = new User();
        $user->setUsername('alcaeus');
        $user->setUniqueGroups(new ArrayCollection([new Group('admins')]));
        $this->dm->persist($user);

        // Collections using addToSet are written after the insert
        $this->createFailPoint('update');
        $this->assertFlushFails();

        self::assertSame(1, $this->countDocuments(User::class));

        $this->dm->flush();

        self::assertSame(1, $this->countDocuments(User::class, ['uniqueGroups' => ['$size' => 1]]));
        $this->assertNothingLeftToFlush();
    }

    public function testLockFailureKeepsEarlierUpdatesAndCanBeResolved(): void
    {
        $first  = new VersionedUser();
        $second = new VersionedUser();
        $first->setUsername('alcaeus');
        $second->setUsername('jmikola');
        $this->dm->persist($first);
        $this->dm->persist($second);
        $this->dm->flush();

        // Another process changes the second document
        $this->dm->getDocumentCollection(VersionedUser::class)->updateOne(['username' => 'jmikola'], ['$inc' => ['version' => 1]]);

        $first->setUsername('malarzm');
        $second->setUsername('GromNaN');

        $this->assertFlushFails(LockException::class);

        self::assertSame(1, $this->countDocuments(VersionedUser::class, ['username' => 'malarzm', 'version' => 2]));

        $this->dm->detach($second);
        $this->dm->flush();

        self::assertSame(2, $first->getVersion());
        self::assertSame(1, $this->countDocuments(VersionedUser::class, ['username' => 'jmikola']));
        $this->assertNothingLeftToFlush();
    }

    public function testUnwrittenInsertWithUnknownOutcomeIsSentAfterRefresh(): void
    {
        $user = $this->createForumUser('alcaeus');
        $this->dm->persist($user);

        $this->createFailPoint('insert', times: 2, closeConnection: true);
        $this->assertFlushFails();

        $exception = $this->assertFlushFails(DocumentsNeedRefreshException::class);
        self::assertInstanceOf(DocumentsNeedRefreshException::class, $exception);
        self::assertSame([$user], $exception->getDocuments());

        $this->dm->refresh($user);
        $this->dm->flush();

        self::assertSame(1, $this->countDocuments(ForumUser::class));
        $this->assertNothingLeftToFlush();
    }

    public function testWrittenInsertWithUnknownOutcomeIsNotSentAgainAfterRefresh(): void
    {
        $user = $this->createForumUser('alcaeus');
        $this->dm->persist($user);

        $this->failWithWriteConcernError('insert');
        $this->assertFlushFails();
        $this->assertFlushFails(DocumentsNeedRefreshException::class);

        $this->dm->refresh($user);

        self::assertSame(1, $this->countDocuments(ForumUser::class));
        $this->assertNothingLeftToFlush();
    }

    public function testRefreshResolvesUpdateWithUnknownOutcome(): void
    {
        [$user] = $this->persistUsers('alcaeus');
        $user->setCount(5);

        $this->failWithWriteConcernError('update');
        $this->assertFlushFails();
        $this->assertFlushFails(DocumentsNeedRefreshException::class);

        $this->dm->refresh($user);

        self::assertSame(5, $user->getCount());
        $this->assertNothingLeftToFlush();
        self::assertSame(1, $this->countDocuments(User::class, ['count' => 5]));
    }

    public function testDetachingDocumentWithUnknownOutcomeAllowsFlushingOthers(): void
    {
        [$first, $second] = $this->persistUsers('alcaeus', 'jmikola');
        $first->setCount(5);
        $second->setCount(5);

        $this->createFailPoint('update', times: 2, closeConnection: true);
        $this->assertFlushFails();

        $this->dm->detach($first);
        $this->dm->flush();

        self::assertSame(1, $this->countDocuments(User::class, ['username' => 'jmikola', 'count' => 5]));
        self::assertSame(0, $this->countDocuments(User::class, ['username' => 'alcaeus', 'count' => 5]));
    }

    public function testPartiallyWrittenCollectionRequiresRefresh(): void
    {
        $user = new User();
        $user->setUsername('alcaeus');
        $user->setUniqueGroups(new ArrayCollection([new Group('admins'), new Group('users')]));
        $this->dm->persist($user);
        $this->dm->flush();

        $user->getUniqueGroups()->remove(0);

        // Removing an element takes an $unset and a $pull
        $this->createFailPoint('update', skip: 1);
        $this->assertFlushFails();
        $this->disableFailPoints();

        $this->assertFlushFails(DocumentsNeedRefreshException::class);

        $this->dm->refresh($user);
        $this->assertNothingLeftToFlush();
    }

    public function testDeleteWithUnknownOutcomeIsSentAgain(): void
    {
        [$user] = $this->persistUsers('alcaeus');
        $this->dm->remove($user);

        $this->createFailPoint('delete', times: 2, closeConnection: true);
        $this->assertFlushFails();

        $this->dm->flush();

        self::assertSame(0, $this->countDocuments(User::class));
    }

    private function failWithWriteConcernError(string $command): void
    {
        // The write is applied, but the server reports that it may not last
        $this->dm->getClient()->getManager()->executeCommand('admin', new Command([
            'configureFailPoint' => 'failCommand',
            'mode' => ['times' => 1],
            'data' => [
                'failCommands' => [$command],
                'writeConcernError' => ['code' => 64, 'errmsg' => 'waiting for replication timed out'],
            ],
        ]));
    }

    /** @return list<User> */
    private function persistUsers(string ...$usernames): array
    {
        $users = [];
        foreach ($usernames as $username) {
            $user = new User();
            $user->setUsername($username);
            $this->dm->persist($user);
            $users[] = $user;
        }

        $this->dm->flush();

        return $users;
    }
}
