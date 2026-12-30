<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB\Tests\Functional\Flush;

use Doctrine\ODM\MongoDB\DocumentManager;
use Doctrine\ODM\MongoDB\Tests\BaseTestCase;
use Documents\Address;
use Documents\ForumUser;
use Documents\User;
use MongoDB\BSON\ObjectId;
use MongoDB\Client;
use MongoDB\Driver\Exception\BulkWriteException;
use MongoDB\Driver\Monitoring\CommandFailedEvent;
use MongoDB\Driver\Monitoring\CommandStartedEvent;
use MongoDB\Driver\Monitoring\CommandSubscriber;
use MongoDB\Driver\Monitoring\CommandSucceededEvent;
use Throwable;

use function in_array;

/**
 * Describes what a failed flush leaves behind, both in the database and in the
 * DocumentManager.
 *
 * Assertions are limited to the database and to what a later flush() does, so
 * that they survive changes to how pending operations are tracked internally.
 */
abstract class FlushFailureTestCase extends BaseTestCase
{
    public function testFailedInsertIsWrittenByNextFlush(): void
    {
        $this->dm->persist($this->createForumUser('alcaeus'));
        $this->dm->persist($this->createForumUser('jmikola'));

        $this->createFailPoint('insert');
        $this->assertFlushFails();

        self::assertSame(0, $this->countDocuments(ForumUser::class));

        $this->dm->flush();

        self::assertSame(2, $this->countDocuments(ForumUser::class));
        $this->assertNothingLeftToFlush();
    }

    public function testFailedUpsertIsWrittenByNextFlush(): void
    {
        $user     = $this->createForumUser('alcaeus');
        $user->id = new ObjectId();
        $this->dm->persist($user);

        $this->createFailPoint('update');
        $this->assertFlushFails();

        self::assertSame(0, $this->countDocuments(ForumUser::class));

        $this->dm->flush();

        self::assertSame(1, $this->countDocuments(ForumUser::class, ['username' => 'alcaeus']));
        $this->assertNothingLeftToFlush();
    }

    public function testFailedUpdateIsWrittenByNextFlush(): void
    {
        $user = $this->createForumUser('alcaeus');
        $this->dm->persist($user);
        $this->dm->flush();

        $user->username = 'jmikola';

        $this->createFailPoint('update');
        $this->assertFlushFails();

        self::assertSame(1, $this->countDocuments(ForumUser::class, ['username' => 'alcaeus']));

        $this->dm->flush();

        self::assertSame(1, $this->countDocuments(ForumUser::class, ['username' => 'jmikola']));
        $this->assertNothingLeftToFlush();
    }

    public function testFailedUpdateWithNewEmbeddedDocumentIsWrittenByNextFlush(): void
    {
        $user = new User();
        $user->setUsername('alcaeus');
        $this->dm->persist($user);
        $this->dm->flush();

        $user->setAddress($this->createAddress('Olching'));

        $this->createFailPoint('update');
        $this->assertFlushFails();

        self::assertSame(0, $this->countDocuments(User::class, ['address' => ['$exists' => true]]));

        $this->dm->flush();

        self::assertSame(1, $this->countDocuments(User::class, ['address.city' => 'Olching']));
        $this->assertNothingLeftToFlush();
    }

    public function testFailedUpdateOfEmbeddedDocumentIsWrittenByNextFlush(): void
    {
        $address = $this->createAddress('Olching');
        $user    = new User();
        $user->setUsername('alcaeus');
        $user->setAddress($address);
        $this->dm->persist($user);
        $this->dm->flush();

        $address->setCity('Munich');

        $this->createFailPoint('update');
        $this->assertFlushFails();

        self::assertSame(1, $this->countDocuments(User::class, ['address.city' => 'Olching']));

        $this->dm->flush();

        self::assertSame(1, $this->countDocuments(User::class, ['address.city' => 'Munich']));
        $this->assertNothingLeftToFlush();
    }

    public function testFailedRemovalOfEmbeddedDocumentIsWrittenByNextFlush(): void
    {
        $user = new User();
        $user->setUsername('alcaeus');
        $user->setAddress($this->createAddress('Olching'));
        $this->dm->persist($user);
        $this->dm->flush();

        $user->removeAddress();

        $this->createFailPoint('update');
        $this->assertFlushFails();

        self::assertSame(1, $this->countDocuments(User::class, ['address.city' => 'Olching']));

        $this->dm->flush();

        self::assertSame(0, $this->countDocuments(User::class, ['address' => ['$exists' => true]]));
        $this->assertNothingLeftToFlush();
    }

    public function testFailedDeleteIsWrittenByNextFlush(): void
    {
        $user = new User();
        $user->setUsername('alcaeus');
        $user->setAddress($this->createAddress('Olching'));
        $this->dm->persist($user);
        $this->dm->flush();

        $this->dm->remove($user);

        $this->createFailPoint('delete');
        $this->assertFlushFails();

        self::assertSame(1, $this->countDocuments(User::class));

        $this->dm->flush();

        self::assertSame(0, $this->countDocuments(User::class));
        self::assertFalse($this->dm->contains($user));
        $this->assertNothingLeftToFlush();
    }

    /** A single host ensures that fail points target the server receiving the writes */
    protected static function createTestDocumentManager(): DocumentManager
    {
        $client = new Client(self::getUri(false), [], ['typeMap' => ['root' => 'array', 'document' => 'array']]);

        return DocumentManager::create($client, static::getConfiguration());
    }

    /** @param class-string<Throwable> $expected */
    protected function assertFlushFails(string $expected = BulkWriteException::class): Throwable
    {
        try {
            $this->dm->flush();
        } catch (Throwable $e) {
            self::assertInstanceOf($expected, $e);

            return $e;
        }

        self::fail('Expected exception when flushing');
    }

    protected function assertNothingLeftToFlush(): void
    {
        $subscriber = new class implements CommandSubscriber {
            /** @var list<string> */
            public array $writes = [];

            public function commandStarted(CommandStartedEvent $event): void
            {
                if (! in_array($event->getCommandName(), ['insert', 'update', 'delete'])) {
                    return;
                }

                $this->writes[] = $event->getCommandName();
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
            $this->dm->flush();
        } finally {
            $manager->removeSubscriber($subscriber);
        }

        self::assertSame([], $subscriber->writes);
    }

    /**
     * @param class-string         $className
     * @param array<string, mixed> $filter
     */
    protected function countDocuments(string $className, array $filter = []): int
    {
        return $this->dm->getDocumentCollection($className)->countDocuments($filter);
    }

    protected function createForumUser(string $username): ForumUser
    {
        $user           = new ForumUser();
        $user->username = $username;

        return $user;
    }

    protected function createAddress(string $city): Address
    {
        $address = new Address();
        $address->setCity($city);

        return $address;
    }
}
