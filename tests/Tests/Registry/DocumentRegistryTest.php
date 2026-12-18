<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB\Tests\Registry;

use Doctrine\ODM\MongoDB\DocumentIdentityCollisionException;
use Doctrine\ODM\MongoDB\Registry\DocumentRegistry;
use Doctrine\ODM\MongoDB\Registry\PersistenceState;
use Doctrine\ODM\MongoDB\Tests\CaptureDeprecationMessages;
use Doctrine\ODM\MongoDB\Tests\UnitTestCase;
use Documents\Address;
use Documents\CmsUser;
use MongoDB\BSON\ObjectId;

use function array_map;
use function spl_object_id;
use function sprintf;

class DocumentRegistryTest extends UnitTestCase
{
    use CaptureDeprecationMessages;

    private DocumentRegistry $registry;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registry = new DocumentRegistry($this->config);
    }

    public function testGetObjectStateReturnsNullForUnknownDocument(): void
    {
        self::assertNull($this->registry->getObjectState(new CmsUser()));
    }

    public function testGetOrCreateObjectStateCreatesAndReusesState(): void
    {
        $document = new CmsUser();

        $state = $this->registry->getOrCreateObjectState($document, PersistenceState::Managed);

        self::assertSame(PersistenceState::Managed, $state->state);
        self::assertSame($state, $this->registry->getObjectState($document));
        self::assertSame($state, $this->registry->getOrCreateObjectState($document));
    }

    public function testRemoveObjectStateForgetsTrackedState(): void
    {
        $document = new CmsUser();
        $this->registry->getOrCreateObjectState($document);

        $this->registry->removeObjectState($document);

        self::assertNull($this->registry->getObjectState($document));
    }

    public function testTrackEstablishesStateIdentifierAndIdentityMapEntry(): void
    {
        $document = new CmsUser();
        $class    = $this->dm->getClassMetadata(CmsUser::class);
        $id       = (string) new ObjectId();
        $class->setIdentifierValue($document, $id);

        $wasNewlyAdded = $this->registry->track($class, $document, PersistenceState::Managed, ['username' => 'alice']);

        self::assertTrue($wasNewlyAdded);
        $state = $this->registry->getObjectState($document);
        self::assertSame(PersistenceState::Managed, $state->state);
        self::assertSame($id, $state->identifier);
        self::assertSame(['username' => 'alice'], $state->originalData);
        self::assertSame($document, $this->registry->tryGetById($id, $class));
    }

    public function testTrackDoesNotOverwriteOriginalDataWhenNotGiven(): void
    {
        $document = new CmsUser();
        $class    = $this->dm->getClassMetadata(CmsUser::class);
        $class->setIdentifierValue($document, (string) new ObjectId());

        $this->registry->track($class, $document, PersistenceState::Managed, ['username' => 'alice']);
        $this->registry->track($class, $document, PersistenceState::Managed);

        self::assertSame(['username' => 'alice'], $this->registry->getObjectState($document)->originalData);
    }

    public function testTrackReturnsFalseWhenAlreadyInIdentityMap(): void
    {
        $document = new CmsUser();
        $class    = $this->dm->getClassMetadata(CmsUser::class);
        $class->setIdentifierValue($document, (string) new ObjectId());

        self::assertTrue($this->registry->track($class, $document, PersistenceState::Managed));
        self::assertFalse($this->registry->track($class, $document, PersistenceState::Managed));
    }

    public function testStopTrackingForgetsStateAndIdentityMapEntry(): void
    {
        $document = new CmsUser();
        $class    = $this->dm->getClassMetadata(CmsUser::class);
        $id       = (string) new ObjectId();
        $class->setIdentifierValue($document, $id);
        $this->registry->track($class, $document, PersistenceState::Managed);

        self::assertTrue($this->registry->stopTracking($class, $document));

        self::assertNull($this->registry->getObjectState($document));
        self::assertFalse($this->registry->tryGetById($id, $class));
    }

    public function testStopTrackingOnUntrackedDocumentIsANoop(): void
    {
        self::assertFalse($this->registry->stopTracking($this->dm->getClassMetadata(CmsUser::class), new CmsUser()));
    }

    public function testAddToIdentityMapAndGetById(): void
    {
        $class                                                         = $this->dm->getClassMetadata(CmsUser::class);
        $document                                                      = new CmsUser();
        $id                                                            = new ObjectId();
        $this->registry->getOrCreateObjectState($document)->identifier = (string) $id;

        self::assertTrue($this->registry->addToIdentityMap($class, $document));
        self::assertSame($document, $this->registry->getById((string) $id, $class));
        self::assertSame($document, $this->registry->tryGetById((string) $id, $class));
    }

    public function testAddToIdentityMapReturnsFalseForDuplicateIdentifier(): void
    {
        $class = $this->dm->getClassMetadata(CmsUser::class);
        $id    = (string) new ObjectId();

        $first                                                      = new CmsUser();
        $this->registry->getOrCreateObjectState($first)->identifier = $id;
        self::assertTrue($this->registry->addToIdentityMap($class, $first));

        $second                                                      = new CmsUser();
        $this->registry->getOrCreateObjectState($second)->identifier = $id;

        $result = $this->captureDeprecationMessages(
            fn () => $this->registry->addToIdentityMap($class, $second),
            $errors,
        );

        self::assertFalse($result);
        self::assertCount(1, $errors);
        self::assertStringContainsString('already mapped to the same identifier', $errors[0]);
        self::assertStringContainsString($id, $errors[0]);
    }

    public function testAddToIdentityMapWithoutConfigurationTriggersDeprecation(): void
    {
        $registry = new DocumentRegistry();

        $class = $this->dm->getClassMetadata(CmsUser::class);
        $id    = (string) new ObjectId();

        $first                                                = new CmsUser();
        $registry->getOrCreateObjectState($first)->identifier = $id;
        self::assertTrue($registry->addToIdentityMap($class, $first));

        $second                                                = new CmsUser();
        $registry->getOrCreateObjectState($second)->identifier = $id;

        $result = $this->captureDeprecationMessages(
            static fn () => $registry->addToIdentityMap($class, $second),
            $errors,
        );

        self::assertFalse($result);
        self::assertCount(1, $errors);
    }

    public function testAddToIdentityMapThrowsForDuplicateIdentifierWhenEnabled(): void
    {
        $this->config->setRejectIdCollisionInIdentityMap(true);

        $class = $this->dm->getClassMetadata(CmsUser::class);
        $id    = (string) new ObjectId();

        $first                                                      = new CmsUser();
        $this->registry->getOrCreateObjectState($first)->identifier = $id;
        $this->registry->addToIdentityMap($class, $first);

        $second                                                      = new CmsUser();
        $this->registry->getOrCreateObjectState($second)->identifier = $id;

        $this->expectException(DocumentIdentityCollisionException::class);
        $this->expectExceptionMessage(sprintf(
            "While adding a document of class %s with identifier '%s' to the identity map, "
            . 'another document of class %s was already present for the same identifier.',
            CmsUser::class,
            $id,
            CmsUser::class,
        ));

        $this->registry->addToIdentityMap($class, $second);
    }

    public function testTryGetByIdReturnsFalseWhenNotFound(): void
    {
        $class = $this->dm->getClassMetadata(CmsUser::class);

        self::assertFalse($this->registry->tryGetById((string) new ObjectId(), $class));
    }

    public function testRemoveFromIdentityMap(): void
    {
        $class                                                         = $this->dm->getClassMetadata(CmsUser::class);
        $document                                                      = new CmsUser();
        $id                                                            = (string) new ObjectId();
        $this->registry->getOrCreateObjectState($document)->identifier = $id;
        $this->registry->addToIdentityMap($class, $document);

        self::assertTrue($this->registry->removeFromIdentityMap($class, $document));
        self::assertFalse($this->registry->tryGetById($id, $class));
        self::assertFalse($this->registry->removeFromIdentityMap($class, $document));
    }

    public function testIsInIdentityMapIsFalseWithoutAnIdentifier(): void
    {
        $class    = $this->dm->getClassMetadata(CmsUser::class);
        $document = new CmsUser();

        self::assertFalse($this->registry->isInIdentityMap($class, $document));
    }

    public function testIsInIdentityMapUsesSplObjectIdForDocumentsWithoutAnIdentifierField(): void
    {
        $class    = $this->dm->getClassMetadata(Address::class);
        $document = new Address();

        self::assertFalse($this->registry->isInIdentityMap($class, $document));

        // Documents without an identifier field are keyed by spl_object_id,
        // mirroring what UnitOfWork::persistNew() does for embedded documents.
        $this->registry->getOrCreateObjectState($document)->identifier = spl_object_id($document);
        $this->registry->addToIdentityMap($class, $document);

        self::assertTrue($this->registry->isInIdentityMap($class, $document));
    }

    public function testContainsId(): void
    {
        $class                                                         = $this->dm->getClassMetadata(CmsUser::class);
        $document                                                      = new CmsUser();
        $id                                                            = (string) new ObjectId();
        $this->registry->getOrCreateObjectState($document)->identifier = $id;
        $this->registry->addToIdentityMap($class, $document);

        self::assertTrue($this->registry->containsId(new ObjectId($id), $class->name));
        self::assertFalse($this->registry->containsId(new ObjectId(), $class->name));
    }

    public function testGetIdentityMapAndCount(): void
    {
        $class = $this->dm->getClassMetadata(CmsUser::class);

        self::assertCount(0, $this->registry);
        self::assertSame([], $this->registry->getIdentityMap());

        $document                                                      = new CmsUser();
        $this->registry->getOrCreateObjectState($document)->identifier = (string) new ObjectId();
        $this->registry->addToIdentityMap($class, $document);

        self::assertCount(1, $this->registry);
        self::assertSame([CmsUser::class => [$document]], array_map('array_values', $this->registry->getIdentityMap()));
    }

    public function testClearResetsBothObjectStatesAndIdentityMap(): void
    {
        $class                                                         = $this->dm->getClassMetadata(CmsUser::class);
        $document                                                      = new CmsUser();
        $this->registry->getOrCreateObjectState($document)->identifier = (string) new ObjectId();
        $this->registry->addToIdentityMap($class, $document);

        $this->registry->clear();

        self::assertNull($this->registry->getObjectState($document));
        self::assertCount(0, $this->registry);
        self::assertSame([], $this->registry->getIdentityMap());
    }
}
