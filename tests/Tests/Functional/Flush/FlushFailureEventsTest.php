<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB\Tests\Functional\Flush;

use Doctrine\ODM\MongoDB\DocumentManager;
use Doctrine\ODM\MongoDB\Event\PreUpdateEventArgs;
use Doctrine\ODM\MongoDB\Events;
use Doctrine\ODM\MongoDB\Tests\BaseTestCase;
use Documents\ForumUser;
use Documents\User;
use MongoDB\Client;
use MongoDB\Driver\Exception\BulkWriteException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_count_values;

/** Which events a listener sees when a flush is retried or fails */
class FlushFailureEventsTest extends BaseTestCase
{
    /** @var list<string> */
    private array $events = [];

    public function setUp(): void
    {
        parent::setUp();

        $this->events = [];
    }

    /** @return iterable<string, array{bool}> */
    public static function provideTransactionModes(): iterable
    {
        yield 'without transaction' => [false];
        yield 'with transaction' => [true];
    }

    #[DataProvider('provideTransactionModes')]
    public function testFailedInsertFiresEventsAgainOnNextFlush(bool $transactional): void
    {
        $this->useTransactions($transactional);
        $this->recordEvents();

        $user           = new ForumUser();
        $user->username = 'alcaeus';
        $this->dm->persist($user);

        $this->createFailPoint('insert');
        $this->assertFlushFails();

        self::assertSame(
            [Events::prePersist => 1, Events::preFlush => 1, Events::onFlush => 1],
            array_count_values($this->events),
        );

        $this->events = [];
        $this->dm->flush();

        self::assertSame([Events::preFlush, Events::onFlush, Events::postPersist, Events::postFlush], $this->events);
    }

    public function testEarlierUpdatesFirePostUpdateWhenLaterOneFailsWithoutTransaction(): void
    {
        $this->useTransactions(false);
        [$first, $second] = $this->persistTwoUsers();
        $this->recordEvents();

        $first->setUsername('malarzm');
        $second->setUsername('GromNaN');

        $this->createFailPoint('update', skip: 1);
        $this->assertFlushFails();
        $this->disableFailPoints();

        self::assertSame(1, $this->countEvents(Events::postUpdate));

        $this->events = [];
        $this->dm->flush();

        // Only the second user is left to update
        self::assertSame(1, $this->countEvents(Events::postUpdate));
    }

    public function testDocumentsInsertedBeforeFailingOneGetPostPersist(): void
    {
        $this->useTransactions(false);
        $this->dm->getDocumentCollection(ForumUser::class)->createIndex(['username' => 1], ['unique' => true]);
        $this->recordEvents();

        foreach (['alcaeus', 'alcaeus'] as $username) {
            $user           = new ForumUser();
            $user->username = $username;
            $this->dm->persist($user);
        }

        $this->assertFlushFails();

        self::assertSame(1, $this->countEvents(Events::postPersist));
    }

    public function testPreUpdateChangeIsKeptWhenTransactionIsRetried(): void
    {
        $this->useTransactions(true);
        [$user] = $this->persistTwoUsers();

        $this->dm->getEventManager()->addEventListener(Events::preUpdate, new class {
            public function preUpdate(PreUpdateEventArgs $args): void
            {
                $user = $args->getDocument();
                $user->setHits($user->getHits() + 1);

                $dm = $args->getDocumentManager();
                $dm->getUnitOfWork()->recomputeSingleDocumentChangeSet($dm->getClassMetadata($user::class), $user);
            }
        });

        $user->setUsername('malarzm');

        $this->createFailPoint('commitTransaction', transient: true);
        $this->dm->flush();

        self::assertSame(1, $user->getHits());
        self::assertSame(1, $this->dm->getDocumentCollection(User::class)->countDocuments(['username' => 'malarzm', 'hits' => 1]));
    }

    private function useTransactions(bool $transactional): void
    {
        if ($transactional) {
            $this->skipTestIfNoTransactionSupport();
        }

        $this->dm->getConfiguration()->setUseTransactionalFlush($transactional);
    }

    private function countEvents(string $event): int
    {
        return array_count_values($this->events)[$event] ?? 0;
    }

    private function recordEvents(): void
    {
        $events   = [Events::prePersist, Events::preFlush, Events::onFlush, Events::postPersist, Events::postUpdate, Events::postFlush];
        $recorder = new class ($this->events) {
            /** @param list<string> $events */
            public function __construct(private array &$events)
            {
            }

            /** @param array<mixed> $arguments */
            public function __call(string $event, array $arguments): void
            {
                $this->events[] = $event;
            }
        };

        $this->dm->getEventManager()->addEventListener($events, $recorder);
    }

    /** @return array{User, User} */
    private function persistTwoUsers(): array
    {
        $first = new User();
        $first->setUsername('alcaeus');
        $second = new User();
        $second->setUsername('jmikola');
        $this->dm->persist($first);
        $this->dm->persist($second);
        $this->dm->flush();

        return [$first, $second];
    }

    private function assertFlushFails(): void
    {
        try {
            $this->dm->flush();
            self::fail('Expected exception when flushing');
        } catch (BulkWriteException) {
        }
    }

    protected static function createTestDocumentManager(): DocumentManager
    {
        $client = new Client(self::getUri(false), [], ['typeMap' => ['root' => 'array', 'document' => 'array']]);

        return DocumentManager::create($client, static::getConfiguration());
    }
}
