<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB\Tests\Functional\Flush;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ODM\MongoDB\LockException;
use Documents\ForumUser;
use Documents\Group;
use Documents\Phonenumber;
use Documents\User;
use Documents\VersionedUser;
use MongoDB\BSON\ObjectId;

/**
 * Without a transaction, writes made before the failing one stay in the
 * database, but the DocumentManager still considers them pending. Behaviour
 * marked as wrong is recorded here so that any change to it is deliberate.
 */
class NonTransactionalFlushFailureTest extends FlushFailureTestCase
{
    protected static bool $allowsTransactions = false;

    public function testPartiallyFailedInsertIsNotRecoverable(): void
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

        // Wrong behaviour: the document that was written is inserted again
        $exception = $this->assertFlushFails();
        self::assertStringContainsString('_id_', $exception->getMessage());
        self::assertSame(1, $this->countDocuments(ForumUser::class));
    }

    public function testPartiallyFailedInsertWithEmbeddedDocumentIsNotRecoverable(): void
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

        // Wrong behaviour: the document that was written is inserted again
        $exception = $this->assertFlushFails();
        self::assertStringContainsString('_id_', $exception->getMessage());
        self::assertSame(1, $this->countDocuments(User::class));
    }

    public function testPartiallyFailedUpdateRepeatsSuccessfulUpdates(): void
    {
        [$first, $second] = $this->persistUsers('alcaeus', 'jmikola');

        $first->setCount(5);
        $second->setCount(5);

        $this->createFailPoint('update', skip: 1);
        $this->assertFlushFails();
        $this->disableFailPoints();

        self::assertSame(1, $this->countDocuments(User::class, ['count' => 5]));

        $this->dm->flush();

        // Wrong behaviour: the increment of the written document is applied again
        self::assertSame(1, $this->countDocuments(User::class, ['count' => 10]));
        self::assertSame(1, $this->countDocuments(User::class, ['count' => 5]));
        $this->assertNothingLeftToFlush();
    }

    public function testPartiallyFailedUpsertRepeatsSuccessfulUpserts(): void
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

        // Wrong behaviour: the increment of the written document is applied again
        self::assertSame(1, $this->countDocuments(User::class, ['count' => 10]));
        self::assertSame(1, $this->countDocuments(User::class, ['count' => 5]));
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

    public function testFailedCollectionWriteAfterUpdateRepeatsTheUpdate(): void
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

        // Wrong behaviour: the increment is applied again
        self::assertSame(1, $this->countDocuments(User::class, ['count' => 10, 'phonenumbers' => ['$size' => 1]]));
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

    public function testFailedCollectionWriteAfterInsertIsNotRecoverable(): void
    {
        $user = new User();
        $user->setUsername('alcaeus');
        $user->setUniqueGroups(new ArrayCollection([new Group('admins')]));
        $this->dm->persist($user);

        // Collections using addToSet are written after the insert
        $this->createFailPoint('update');
        $this->assertFlushFails();

        self::assertSame(1, $this->countDocuments(User::class));

        // Wrong behaviour: the document that was written is inserted again
        $exception = $this->assertFlushFails();
        self::assertStringContainsString('_id_', $exception->getMessage());
        self::assertSame(0, $this->countDocuments(User::class, ['uniqueGroups' => ['$exists' => true]]));
    }

    public function testLockFailureRepeatsEarlierUpdates(): void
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

        // Wrong behaviour: the written document is updated again, bumping its version
        self::assertSame(3, $first->getVersion());
        self::assertSame(1, $this->countDocuments(VersionedUser::class, ['username' => 'jmikola']));
        $this->assertNothingLeftToFlush();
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
