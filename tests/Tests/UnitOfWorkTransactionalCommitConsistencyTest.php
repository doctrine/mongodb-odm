<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB\Tests;

use Doctrine\ODM\MongoDB\Configuration;
use Doctrine\ODM\MongoDB\DocumentManager;
use Documents\Address;
use Documents\Book;
use Documents\Chapter;
use Documents\ForumUser;
use Documents\FriendUser;
use Documents\Phonenumber;
use Documents\User;
use Documents\VersionedUser;
use MongoDB\BSON\ObjectId;
use MongoDB\Client;
use MongoDB\Driver\Exception\BulkWriteException;
use MongoDB\Driver\Exception\RuntimeException;
use Throwable;

class UnitOfWorkTransactionalCommitConsistencyTest extends BaseTestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $this->skipTestIfNoTransactionSupport();
    }

    public function testFatalInsertError(): void
    {
        $firstUser           = new ForumUser();
        $firstUser->username = 'alcaeus';
        $this->uow->persist($firstUser);

        $secondUser           = new ForumUser();
        $secondUser->username = 'jmikola';
        $this->uow->persist($secondUser);

        $friendUser = new FriendUser('GromNaN');
        $this->uow->persist($friendUser);

        $this->createFailPoint('insert');

        try {
            $this->uow->commit();
            self::fail('Expected exception when committing');
        } catch (Throwable $e) {
            self::assertInstanceOf(BulkWriteException::class, $e);
            self::assertSame(192, $e->getCode());
        }

        self::assertSame(
            0,
            $this->dm->getDocumentCollection(ForumUser::class)->countDocuments(),
        );

        self::assertSame(
            0,
            $this->dm->getDocumentCollection(FriendUser::class)->countDocuments(),
        );

        self::assertTrue($this->uow->isScheduledForInsert($firstUser));
        self::assertNotEquals([], $this->uow->getDocumentChangeSet($firstUser));

        self::assertTrue($this->uow->isScheduledForInsert($secondUser));
        self::assertNotEquals([], $this->uow->getDocumentChangeSet($secondUser));

        self::assertTrue($this->uow->isScheduledForInsert($friendUser));
        self::assertNotEquals([], $this->uow->getDocumentChangeSet($friendUser));
    }

    public function testTransientInsertError(): void
    {
        $firstUser           = new ForumUser();
        $firstUser->username = 'alcaeus';
        $this->uow->persist($firstUser);

        $secondUser           = new ForumUser();
        $secondUser->username = 'jmikola';
        $this->uow->persist($secondUser);

        $friendUser = new FriendUser('GromNaN');
        $this->uow->persist($friendUser);

        // Add a failpoint that triggers a transient error. The transaction will be retried and succeeds
        $this->createFailPoint('insert', transient: true);

        $this->uow->commit();

        self::assertSame(
            2,
            $this->dm->getDocumentCollection(ForumUser::class)->countDocuments(),
        );

        self::assertSame(
            1,
            $this->dm->getDocumentCollection(FriendUser::class)->countDocuments(),
        );

        self::assertFalse($this->uow->isScheduledForInsert($firstUser));
        self::assertEquals([], $this->uow->getDocumentChangeSet($firstUser));

        self::assertFalse($this->uow->isScheduledForInsert($secondUser));
        self::assertEquals([], $this->uow->getDocumentChangeSet($secondUser));

        self::assertFalse($this->uow->isScheduledForInsert($friendUser));
        self::assertEquals([], $this->uow->getDocumentChangeSet($friendUser));
    }

    public function testMultipleTransientErrors(): void
    {
        $firstUser           = new ForumUser();
        $firstUser->username = 'alcaeus';
        $this->uow->persist($firstUser);

        $secondUser           = new ForumUser();
        $secondUser->username = 'jmikola';
        $this->uow->persist($secondUser);

        $friendUser = new FriendUser('GromNaN');
        $this->uow->persist($friendUser);

        // Add a failpoint that triggers multiple transient errors. The transaction is expected to fail
        $this->createFailPoint('insert', transient: true, times: 2);

        try {
            $this->uow->commit();
            self::fail('Expected exception when committing');
        } catch (Throwable $e) {
            self::assertInstanceOf(BulkWriteException::class, $e);
            self::assertSame(192, $e->getCode());
        }

        self::assertSame(
            0,
            $this->dm->getDocumentCollection(ForumUser::class)->countDocuments(),
        );

        self::assertSame(
            0,
            $this->dm->getDocumentCollection(FriendUser::class)->countDocuments(),
        );

        self::assertTrue($this->uow->isScheduledForInsert($firstUser));
        self::assertNotEquals([], $this->uow->getDocumentChangeSet($firstUser));

        self::assertTrue($this->uow->isScheduledForInsert($secondUser));
        self::assertNotEquals([], $this->uow->getDocumentChangeSet($secondUser));

        self::assertTrue($this->uow->isScheduledForInsert($friendUser));
        self::assertNotEquals([], $this->uow->getDocumentChangeSet($friendUser));
    }

    public function testDuplicateKeyError(): void
    {
        // Create a unique index on the collection to let the second insert fail
        $collection = $this->dm->getDocumentCollection(ForumUser::class);
        $collection->createIndex(['username' => 1], ['unique' => true]);

        $firstUser           = new ForumUser();
        $firstUser->username = 'alcaeus';
        $this->uow->persist($firstUser);

        $secondUser           = new ForumUser();
        $secondUser->username = 'alcaeus';
        $this->uow->persist($secondUser);

        $thirdUser           = new ForumUser();
        $thirdUser->username = 'jmikola';
        $this->uow->persist($thirdUser);

        try {
            $this->uow->commit();
            self::fail('Expected exception when committing');
        } catch (Throwable $e) {
            self::assertInstanceOf(BulkWriteException::class, $e);
            self::assertSame(11000, $e->getCode()); // Duplicate key
        }

        // No users inserted
        self::assertSame(
            0,
            $this->dm->getDocumentCollection(ForumUser::class)->countDocuments(),
        );

        self::assertTrue($this->uow->isScheduledForInsert($firstUser));
        self::assertNotEquals([], $this->uow->getDocumentChangeSet($firstUser));

        self::assertTrue($this->uow->isScheduledForInsert($secondUser));
        self::assertNotEquals([], $this->uow->getDocumentChangeSet($secondUser));

        self::assertTrue($this->uow->isScheduledForInsert($thirdUser));
        self::assertNotEquals([], $this->uow->getDocumentChangeSet($thirdUser));
    }

    public function testFatalInsertErrorWithEmbeddedDocument(): void
    {
        // Create a unique index on the collection to let the second insert fail
        $collection = $this->dm->getDocumentCollection(User::class);
        $collection->createIndex(['username' => 1], ['unique' => true]);

        $firstAddress = new Address();
        $firstAddress->setCity('Olching');
        $firstUser = new User();
        $firstUser->setUsername('alcaeus');
        $firstUser->setAddress($firstAddress);

        $secondAddress = new Address();
        $secondAddress->setCity('Olching');
        $secondUser = new User();
        $secondUser->setUsername('alcaeus');
        $secondUser->setAddress($secondAddress);

        $this->uow->persist($firstUser);
        $this->uow->persist($secondUser);

        try {
            $this->uow->commit();
            self::fail('Expected exception when committing');
        } catch (Throwable $e) {
            self::assertInstanceOf(BulkWriteException::class, $e);
            self::assertSame(11000, $e->getCode());
        }

        self::assertSame(0, $collection->countDocuments());

        $this->assertTrue($this->uow->isScheduledForInsert($firstUser));
        $this->assertNotEquals([], $this->uow->getDocumentChangeSet($firstUser));
        $this->assertTrue($this->uow->isScheduledForInsert($firstAddress));
        $this->assertNotEquals([], $this->uow->getDocumentChangeSet($firstAddress));

        $this->assertTrue($this->uow->isScheduledForInsert($secondUser));
        $this->assertNotEquals([], $this->uow->getDocumentChangeSet($secondUser));
        $this->assertTrue($this->uow->isScheduledForInsert($secondAddress));
        $this->assertNotEquals([], $this->uow->getDocumentChangeSet($secondAddress));
    }

    public function testFatalUpsertError(): void
    {
        $user           = new ForumUser();
        $user->id       = new ObjectId(); // Specifying an identifier makes this an upsert
        $user->username = 'alcaeus';
        $this->uow->persist($user);

        $this->createFailPoint('update');

        try {
            $this->uow->commit();
            self::fail('Expected exception when committing');
        } catch (Throwable $e) {
            self::assertInstanceOf(BulkWriteException::class, $e);
            self::assertSame(192, $e->getCode());
        }

        // No document was inserted
        self::assertSame(
            0,
            $this->dm->getDocumentCollection(ForumUser::class)->countDocuments(),
        );

        self::assertTrue($this->uow->isScheduledForUpsert($user));
        self::assertNotEquals([], $this->uow->getDocumentChangeSet($user));
    }

    public function testTransientUpsertError(): void
    {
        $user           = new ForumUser();
        $user->id       = new ObjectId(); // Specifying an identifier makes this an upsert
        $user->username = 'alcaeus';
        $this->uow->persist($user);

        $this->createFailPoint('update', transient: true);

        $this->uow->commit();

        self::assertSame(
            1,
            $this->dm->getDocumentCollection(ForumUser::class)->countDocuments(),
        );

        self::assertFalse($this->uow->isScheduledForUpsert($user));
        self::assertEquals([], $this->uow->getDocumentChangeSet($user));
    }

    public function testFatalUpdateError(): void
    {
        $user           = new ForumUser();
        $user->username = 'alcaeus';
        $this->uow->persist($user);
        $this->uow->commit();

        $user->username = 'jmikola';

        $this->createFailPoint('update');

        try {
            $this->uow->commit();
            self::fail('Expected exception when committing');
        } catch (Throwable $e) {
            self::assertInstanceOf(BulkWriteException::class, $e);
            self::assertSame(192, $e->getCode());
        }

        self::assertSame(
            1,
            $this->dm->getDocumentCollection(ForumUser::class)->countDocuments(['username' => 'alcaeus']),
        );

        self::assertTrue($this->uow->isScheduledForUpdate($user));
        self::assertNotEquals([], $this->uow->getDocumentChangeSet($user));
    }

    public function testTransientUpdateError(): void
    {
        $user           = new ForumUser();
        $user->username = 'alcaeus';
        $this->uow->persist($user);
        $this->uow->commit();

        $user->username = 'jmikola';

        $this->createFailPoint('update', transient: true);

        $this->uow->commit();

        self::assertSame(
            1,
            $this->dm->getDocumentCollection(ForumUser::class)->countDocuments(['username' => 'jmikola']),
        );

        self::assertFalse($this->uow->isScheduledForUpdate($user));
        self::assertEquals([], $this->uow->getDocumentChangeSet($user));
    }

    public function testFatalUpdateErrorWithNewEmbeddedDocument(): void
    {
        $user = new User();
        $user->setUsername('alcaeus');

        $this->uow->persist($user);
        $this->uow->commit();

        $address = new Address();
        $address->setCity('Olching');
        $user->setAddress($address);

        $this->createFailPoint('update');

        try {
            $this->uow->commit();
            self::fail('Expected exception when committing');
        } catch (Throwable $e) {
            self::assertInstanceOf(BulkWriteException::class, $e);
            self::assertSame(192, $e->getCode());
        }

        $this->assertTrue($this->uow->isScheduledForUpdate($user));
        $this->assertNotEquals([], $this->uow->getDocumentChangeSet($user));
        $this->assertTrue($this->uow->isScheduledForInsert($address));
        $this->assertNotEquals([], $this->uow->getDocumentChangeSet($address));
    }

    public function testTransientUpdateErrorWithNewEmbeddedDocument(): void
    {
        $user = new User();
        $user->setUsername('alcaeus');

        $this->uow->persist($user);
        $this->uow->commit();

        $address = new Address();
        $address->setCity('Olching');
        $user->setAddress($address);

        $this->createFailPoint('update', transient: true);

        $this->uow->commit();

        $this->assertFalse($this->uow->isScheduledForUpdate($user));
        $this->assertEquals([], $this->uow->getDocumentChangeSet($user));
        $this->assertFalse($this->uow->isScheduledForInsert($address));
        $this->assertEquals([], $this->uow->getDocumentChangeSet($address));
    }

    public function testFatalUpdateErrorOfEmbeddedDocument(): void
    {
        $address = new Address();
        $address->setCity('Olching');

        $user = new User();
        $user->setUsername('alcaeus');
        $user->setAddress($address);

        $this->uow->persist($user);
        $this->uow->commit();

        $address->setCity('Munich');

        $this->createFailPoint('update');

        try {
            $this->uow->commit();
            self::fail('Expected exception when committing');
        } catch (Throwable $e) {
            self::assertInstanceOf(BulkWriteException::class, $e);
            self::assertSame(192, $e->getCode());
        }

        $this->assertTrue($this->uow->isScheduledForUpdate($user));
        $this->assertNotEquals([], $this->uow->getDocumentChangeSet($user));
        $this->assertTrue($this->uow->isScheduledForUpdate($address));
        $this->assertNotEquals([], $this->uow->getDocumentChangeSet($address));
    }

    public function testTransientUpdateErrorOfEmbeddedDocument(): void
    {
        $address = new Address();
        $address->setCity('Olching');

        $user = new User();
        $user->setUsername('alcaeus');
        $user->setAddress($address);

        $this->uow->persist($user);
        $this->uow->commit();

        $address->setCity('Munich');

        $this->createFailPoint('update', transient: true);

        $this->uow->commit();

        $this->assertFalse($this->uow->isScheduledForUpdate($user));
        $this->assertEquals([], $this->uow->getDocumentChangeSet($user));
        $this->assertFalse($this->uow->isScheduledForUpdate($address));
        $this->assertEquals([], $this->uow->getDocumentChangeSet($address));
    }

    public function testFatalUpdateErrorWithRemovedEmbeddedDocument(): void
    {
        $address = new Address();
        $address->setCity('Olching');

        $user = new User();
        $user->setUsername('alcaeus');
        $user->setAddress($address);

        $this->uow->persist($user);
        $this->uow->commit();

        $user->removeAddress();

        $this->createFailPoint('update');

        try {
            $this->uow->commit();
            self::fail('Expected exception when committing');
        } catch (Throwable $e) {
            self::assertInstanceOf(BulkWriteException::class, $e);
            self::assertSame(192, $e->getCode());
        }

        $this->assertTrue($this->uow->isScheduledForUpdate($user));
        $this->assertNotEquals([], $this->uow->getDocumentChangeSet($user));
        $this->assertTrue($this->uow->isScheduledForDelete($address));

        // As $address is orphaned after changeset computation, it is removed from the identity map
        $this->assertFalse($this->dm->getDocumentRegistry()->isInIdentityMap($this->dm->getClassMetadata(Address::class), $address));
    }

    public function testTransientUpdateErrorWithRemovedEmbeddedDocument(): void
    {
        $address = new Address();
        $address->setCity('Olching');

        $user = new User();
        $user->setUsername('alcaeus');
        $user->setAddress($address);

        $this->uow->persist($user);
        $this->uow->commit();

        $user->removeAddress();

        $this->createFailPoint('update', transient: true);

        $this->uow->commit();

        $this->assertFalse($this->uow->isScheduledForUpdate($user));
        $this->assertEquals([], $this->uow->getDocumentChangeSet($user));
        $this->assertFalse($this->uow->isScheduledForDelete($address));
        $this->assertFalse($this->dm->getDocumentRegistry()->isInIdentityMap($this->dm->getClassMetadata(Address::class), $address));
    }

    public function testFatalDeleteErrorWithEmbeddedDocument(): void
    {
        $address = new Address();
        $address->setCity('Olching');

        $user = new User();
        $user->setUsername('alcaeus');
        $user->setAddress($address);

        $this->uow->persist($user);
        $this->uow->commit();

        $this->uow->remove($user);

        $this->createFailPoint('delete');

        try {
            $this->uow->commit();
            self::fail('Expected exception when committing');
        } catch (Throwable $e) {
            self::assertInstanceOf(BulkWriteException::class, $e);
            self::assertSame(192, $e->getCode());
        }

        // The document still exists, the deletion is still scheduled
        self::assertSame(
            1,
            $this->dm->getDocumentCollection(User::class)->countDocuments(['username' => 'alcaeus']),
        );

        self::assertTrue($this->uow->isScheduledForDelete($user));
        self::assertTrue($this->uow->isScheduledForDelete($address));
    }

    public function testTransientDeleteErrorWithEmbeddedDocument(): void
    {
        $address = new Address();
        $address->setCity('Olching');

        $user = new User();
        $user->setUsername('alcaeus');
        $user->setAddress($address);

        $this->uow->persist($user);
        $this->uow->commit();

        $this->uow->remove($user);

        $this->createFailPoint('delete', transient: true);

        $this->uow->commit();

        self::assertSame(
            0,
            $this->dm->getDocumentCollection(User::class)->countDocuments(['username' => 'alcaeus']),
        );

        self::assertFalse($this->uow->isScheduledForDelete($address));
        self::assertFalse($this->uow->isScheduledForDelete($user));
    }

    public function testTransientErrorPreservesCollectionChangesets(): void
    {
        // Create a dummy user so that we later have a user to remove
        $fooUser = new User();
        $fooUser->setUsername('foo');
        $this->uow->persist($fooUser);
        $this->uow->commit();

        // Create a new user with a collection update
        $alcaeus = new User();
        // Set an identifier to force an upsert, which causes separate queries
        // for collection updates
        $alcaeus->setId(new ObjectId());
        $alcaeus->setUsername('alcaeus');
        $alcaeus->getPhonenumbers()->add(new Phonenumber('12345'));
        $this->uow->persist($alcaeus);

        // Remove fooUser and create a transient failpoint to force the deletion
        // to fail. This exposes the issue with collections
        $this->uow->remove($fooUser);
        $this->createFailPoint('delete', transient: true);

        $this->uow->commit();

        $this->dm->clear();
        $check = $this->dm->find(User::class, $alcaeus->getId());
        self::assertNotNull($check);
        self::assertCount(1, $check->getPhonenumbers());
    }

    public function testTransientCommitTransactionErrorIsRetried(): void
    {
        $user           = new ForumUser();
        $user->username = 'alcaeus';
        $this->uow->persist($user);

        // A single transient error on commitTransaction restarts the transaction
        // (re-running the callback) and succeeds on the second attempt.
        $this->createFailPoint('commitTransaction', transient: true);

        $this->uow->commit();

        self::assertSame(
            1,
            $this->dm->getDocumentCollection(ForumUser::class)->countDocuments(),
        );
    }

    public function testUnknownTransactionCommitResultIsRetried(): void
    {
        $user           = new ForumUser();
        $user->username = 'alcaeus';
        $this->uow->persist($user);

        // A single UnknownTransactionCommitResult error retries the commitTransaction
        // command itself, without re-running the callback.
        $this->createFailPoint('commitTransaction', errorLabels: ['UnknownTransactionCommitResult']);

        $this->uow->commit();

        self::assertSame(
            1,
            $this->dm->getDocumentCollection(ForumUser::class)->countDocuments(),
        );
    }

    public function testMultipleTransientCommitTransactionErrorsExhaustRetries(): void
    {
        $user           = new ForumUser();
        $user->username = 'alcaeus';
        $this->uow->persist($user);

        // Two transient errors on commitTransaction exhaust the retry budget: the
        // callback is re-run once, fails transiently again, and the exception propagates.
        $this->createFailPoint('commitTransaction', transient: true, times: 2);

        try {
            $this->uow->commit();
            self::fail('Expected exception when committing');
        } catch (Throwable $e) {
            self::assertInstanceOf(RuntimeException::class, $e);
        }

        self::assertSame(
            0,
            $this->dm->getDocumentCollection(ForumUser::class)->countDocuments(),
        );

        self::assertTrue($this->uow->isScheduledForInsert($user));
    }

    public function testMaxTimeMSExpiredDuringCommitIsNotRetried(): void
    {
        $user           = new ForumUser();
        $user->username = 'alcaeus';
        $this->uow->persist($user);

        // Even though it carries the UnknownTransactionCommitResult label, error
        // code 50 (MaxTimeMSExpired) must not be retried.
        $this->createFailPoint(
            'commitTransaction',
            errorCode: 50,
            errorLabels: ['UnknownTransactionCommitResult'],
        );

        try {
            $this->uow->commit();
            self::fail('Expected exception when committing');
        } catch (Throwable $e) {
            self::assertInstanceOf(RuntimeException::class, $e);
            self::assertSame(50, $e->getCode());
        }

        self::assertSame(
            0,
            $this->dm->getDocumentCollection(ForumUser::class)->countDocuments(),
        );

        self::assertTrue($this->uow->isScheduledForInsert($user));
    }

    public function testTransientCommitTransactionErrorOnVersionedUpdateIsRetried(): void
    {
        $user = new VersionedUser();
        $user->setUsername('alcaeus');
        $this->uow->persist($user);
        $this->uow->commit();

        $user->setUsername('jmikola');

        // The update succeeds on the first attempt, so the retry has to expect the same version again
        $this->createFailPoint('commitTransaction', transient: true);

        $this->uow->commit();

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
        $this->uow->persist($user);
        $this->uow->commit();

        $this->uow->remove($user);

        $this->createFailPoint('commitTransaction', transient: true, times: 2);

        try {
            $this->uow->commit();
            self::fail('Expected exception when committing');
        } catch (Throwable $e) {
            self::assertInstanceOf(RuntimeException::class, $e);
        }

        self::assertSame(1, $this->dm->getDocumentCollection(ForumUser::class)->countDocuments());
        self::assertTrue($this->uow->isScheduledForDelete($user));
        self::assertTrue($this->dm->getDocumentRegistry()->isInIdentityMap($this->dm->getClassMetadata(ForumUser::class), $user));
    }

    public function testTransientCommitTransactionErrorOnDeleteIsRetried(): void
    {
        $user           = new ForumUser();
        $user->username = 'alcaeus';
        $this->uow->persist($user);
        $this->uow->commit();

        $this->uow->remove($user);

        $this->createFailPoint('commitTransaction', transient: true);

        $this->uow->commit();

        self::assertSame(0, $this->dm->getDocumentCollection(ForumUser::class)->countDocuments());
        self::assertFalse($this->dm->contains($user));
    }

    public function testTransientCommitTransactionErrorOnVersionedCollectionUpdateIsRetried(): void
    {
        $user = new VersionedUser();
        $user->setUsername('alcaeus');
        $this->uow->persist($user);
        $this->uow->commit();

        // The collection is written by a separate query, which has to expect the new version
        $user->getPhonenumbers()->add(new Phonenumber('12345'));

        $this->createFailPoint('commitTransaction', transient: true);

        $this->uow->commit();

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
        $this->uow->persist($inserted);

        $upserted = new VersionedUser();
        $upserted->setId(new ObjectId());
        $upserted->setUsername('jmikola');
        $this->uow->persist($upserted);

        $this->createFailPoint('commitTransaction', transient: true, times: 2);

        try {
            $this->uow->commit();
            self::fail('Expected exception when committing');
        } catch (Throwable $e) {
            self::assertInstanceOf(RuntimeException::class, $e);
        }

        self::assertNull($inserted->getVersion());
        self::assertNull($upserted->getVersion());
    }

    public function testTransientCommitTransactionErrorOnAtomicCollectionRemovalIsRetried(): void
    {
        $book = new Book();
        $book->chapters->add(new Chapter('Introduction'));
        $this->uow->persist($book);
        $this->uow->commit();

        $book->chapters->clear();

        $this->createFailPoint('commitTransaction', transient: true);

        $this->uow->commit();

        self::assertSame(
            0,
            $this->dm->getDocumentCollection(Book::class)->countDocuments(['chapters' => ['$exists' => true]]),
        );
    }

    public function testTransientCommitTransactionErrorOnAtomicCollectionUpdateIsRetried(): void
    {
        $book = new Book();
        $book->chapters->add(new Chapter('Introduction'));
        $this->uow->persist($book);
        $this->uow->commit();

        $book->chapters->add(new Chapter('Conclusion'));

        $this->createFailPoint('commitTransaction', transient: true);

        $this->uow->commit();

        self::assertSame(
            1,
            $this->dm->getDocumentCollection(Book::class)->countDocuments(['chapters' => ['$size' => 2]]),
        );
    }

    /** Create a document manager with a single host to ensure failpoints target the correct server */
    protected static function createTestDocumentManager(): DocumentManager
    {
        $config = static::getConfiguration();
        $client = new Client(self::getUri(false), [], ['typeMap' => ['root' => 'array', 'document' => 'array']]);

        return DocumentManager::create($client, $config);
    }

    protected static function getConfiguration(): Configuration
    {
        $configuration = parent::getConfiguration();
        $configuration->setUseTransactionalFlush(true);

        return $configuration;
    }
}
