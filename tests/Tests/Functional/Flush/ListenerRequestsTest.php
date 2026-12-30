<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB\Tests\Functional\Flush;

use Closure;
use Doctrine\ODM\MongoDB\DocumentManager;
use Doctrine\ODM\MongoDB\Events;
use Doctrine\ODM\MongoDB\Mapping\Attribute as ODM;
use Doctrine\ODM\MongoDB\Tests\BaseTestCase;
use Doctrine\ODM\MongoDB\Tests\CaptureDeprecationMessages;
use Documents\ForumUser;
use MongoDB\BSON\ObjectId;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * persist() and remove() calls made while a flush is running. Without a
 * transaction, those that the running flush no longer gets to have to be
 * written by the next one.
 */
class ListenerRequestsTest extends BaseTestCase
{
    use CaptureDeprecationMessages;

    protected static bool $allowsTransactions = false;

    #[TestWith([Events::postPersist])]
    #[TestWith([Events::postFlush])]
    #[TestWith([Events::onFlush])]
    #[IgnoreDeprecations]
    public function testPersistNewDocumentFromListener(string $event): void
    {
        $document = $this->createUser('requested');
        $this->listenOnce($event, static fn (DocumentManager $dm) => $dm->persist($document));

        $this->dm->persist($this->createUser('original'));
        $this->dm->flush();

        self::assertTrue($this->dm->contains($document));

        $this->dm->flush();

        self::assertSame(['original', 'requested'], $this->getStoredUsernames());
    }

    #[TestWith([Events::postUpdate])]
    #[TestWith([Events::preUpdate])]
    #[IgnoreDeprecations]
    public function testPersistNewDocumentWhileUpdating(string $event): void
    {
        $original = $this->createUser('original');
        $this->dm->persist($original);
        $this->dm->flush();

        $document = $this->createUser('requested');
        $this->listenOnce($event, static fn (DocumentManager $dm) => $dm->persist($document));

        $original->username = 'updated';
        $this->dm->flush();
        $this->dm->flush();

        self::assertSame(['requested', 'updated'], $this->getStoredUsernames());
    }

    #[IgnoreDeprecations]
    public function testPersistNewDocumentWithIdentifierFromListener(): void
    {
        $document     = $this->createUser('requested');
        $document->id = new ObjectId();
        $this->listenOnce(Events::postPersist, static fn (DocumentManager $dm) => $dm->persist($document));

        $this->dm->persist($this->createUser('original'));
        $this->dm->flush();
        $this->dm->flush();

        self::assertSame(['original', 'requested'], $this->getStoredUsernames());
    }

    #[IgnoreDeprecations]
    public function testDocumentPersistedDuringAnEarlierPhaseIsWrittenCompletely(): void
    {
        $upserted     = $this->createUser('upserted');
        $upserted->id = new ObjectId();
        $document     = $this->createUser('requested');
        $this->listenOnce(Events::postPersist, static fn (DocumentManager $dm) => $dm->persist($document));

        $this->dm->persist($upserted);
        $this->dm->flush();
        $this->dm->flush();

        self::assertSame(['requested', 'upserted'], $this->getStoredUsernames());
    }

    #[TestWith([Events::postPersist])]
    #[TestWith([Events::postFlush])]
    #[IgnoreDeprecations]
    public function testRemoveOtherDocumentFromListener(string $event): void
    {
        $other = $this->createUser('other');
        $this->dm->persist($other);
        $this->dm->flush();

        $this->listenOnce($event, static fn (DocumentManager $dm) => $dm->remove($other));

        $this->dm->persist($this->createUser('original'));
        $this->dm->flush();
        $this->dm->flush();

        self::assertSame(['original'], $this->getStoredUsernames());
    }

    #[IgnoreDeprecations]
    public function testRemoveDocumentFromPostRemove(): void
    {
        $first  = $this->createUser('first');
        $second = $this->createUser('second');
        $this->dm->persist($first);
        $this->dm->persist($second);
        $this->dm->flush();

        $this->listenOnce(Events::postRemove, static fn (DocumentManager $dm) => $dm->remove($second));

        $this->dm->remove($first);
        $this->dm->flush();
        $this->dm->flush();

        self::assertSame([], $this->getStoredUsernames());
    }

    public function testRemoveJustInsertedDocumentFromListener(): void
    {
        $document = $this->createUser('original');
        $this->listenOnce(Events::postPersist, static fn (DocumentManager $dm) => $dm->remove($document));

        $this->dm->persist($document);
        $this->dm->flush();
        $this->dm->flush();

        self::assertSame([], $this->getStoredUsernames());
    }

    #[IgnoreDeprecations]
    public function testPersistModifiedDocumentWithExplicitChangeTrackingFromListener(): void
    {
        $document       = new ListenerRequestsExplicitDocument();
        $document->name = 'original';
        $this->dm->persist($document);
        $this->dm->flush();

        $this->listenOnce(Events::postPersist, static function (DocumentManager $dm) use ($document): void {
            $document->name = 'modified';
            $dm->persist($document);
        });

        $this->dm->persist($this->createUser('trigger'));
        $this->dm->flush();
        $this->dm->flush();
        $this->dm->clear();

        self::assertSame('modified', $this->dm->find(ListenerRequestsExplicitDocument::class, $document->id)->name);
    }

    #[IgnoreDeprecations]
    public function testRequestTheFlushCannotActOnIsDeprecated(): void
    {
        $document = $this->createUser('requested');
        $this->listenOnce(Events::postPersist, static fn (DocumentManager $dm) => $dm->persist($document));
        $this->dm->persist($this->createUser('original'));

        $this->captureDeprecationMessages(fn () => $this->dm->flush(), $errors);

        $deprecation = 'Since doctrine/mongodb-odm 2.19: Calling persist() or remove() during a flush() that can no longer write the change is deprecated and will throw in 3.0. Affected classes: ' . ForumUser::class . '.';
        self::assertContains($deprecation, $errors);

        $this->captureDeprecationMessages(fn () => $this->dm->flush(), $errors);

        self::assertNotContains($deprecation, $errors);
    }

    public function testPersistAndComputeChangeSetInOnFlushIsWrittenByTheRunningFlush(): void
    {
        $document = $this->createUser('requested');
        $this->listenOnce(Events::onFlush, static function (DocumentManager $dm) use ($document): void {
            $dm->persist($document);
            $dm->getUnitOfWork()->computeChangeSet($dm->getClassMetadata(ForumUser::class), $document);
        });

        $this->dm->persist($this->createUser('original'));
        $this->dm->flush();

        self::assertSame(['original', 'requested'], $this->getStoredUsernames());
    }

    #[TestWith([Events::onFlush])]
    #[TestWith([Events::postPersist])]
    public function testRemoveBeforeTheDeletionsIsWrittenByTheRunningFlush(string $event): void
    {
        $other = $this->createUser('other');
        $this->dm->persist($other);
        $this->dm->flush();

        $this->listenOnce($event, static fn (DocumentManager $dm) => $dm->remove($other));

        $this->dm->persist($this->createUser('original'));
        $this->dm->flush();

        self::assertSame(['original'], $this->getStoredUsernames());
    }

    private function createUser(string $username): ForumUser
    {
        $user           = new ForumUser();
        $user->username = $username;

        return $user;
    }

    /** @return list<string> */
    private function getStoredUsernames(): array
    {
        $usernames = [];
        foreach ($this->dm->getDocumentCollection(ForumUser::class)->find([], ['sort' => ['username' => 1]]) as $data) {
            $usernames[] = $data['username'] ?? '<incomplete>';
        }

        return $usernames;
    }

    /** @param Closure(DocumentManager): void $callback */
    private function listenOnce(string $event, Closure $callback): void
    {
        $listener = new class ($this->dm, $callback) {
            private bool $called = false;

            public function __construct(private DocumentManager $dm, private Closure $callback)
            {
            }

            /** @param array<mixed> $arguments */
            public function __call(string $method, array $arguments): void
            {
                if ($this->called) {
                    return;
                }

                $this->called = true;
                ($this->callback)($this->dm);
            }
        };

        $this->dm->getEventManager()->addEventListener($event, $listener);
    }
}

#[ODM\Document]
#[ODM\ChangeTrackingPolicy('DEFERRED_EXPLICIT')]
class ListenerRequestsExplicitDocument
{
    #[ODM\Id]
    public ?string $id = null;

    #[ODM\Field]
    public ?string $name = null;
}
