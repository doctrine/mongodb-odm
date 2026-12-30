<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB\Hydrator;

use Doctrine\Common\EventManager;
use Doctrine\ODM\MongoDB\DocumentManager;
use Doctrine\ODM\MongoDB\PersistentCollection\PersistentCollectionException;
use Doctrine\ODM\MongoDB\PersistentCollection\PersistentCollectionInterface;
use Doctrine\ODM\MongoDB\Proxy\InternalProxy;
use Doctrine\ODM\MongoDB\Query\Query;
use Doctrine\ODM\MongoDB\UnitOfWork;
use Doctrine\ODM\MongoDB\Utility\LifecycleEventManager;
use Doctrine\Persistence\NotifyPropertyChanged;
use ProxyManager\Proxy\GhostObjectInterface;
use RuntimeException;

use function get_class;
use function serialize;
use function sprintf;

use const PHP_VERSION_ID;

/**
 * Brings documents, references and collections to life with data from the
 * database.
 *
 * @internal
 *
 * @phpstan-import-type Hints from UnitOfWork
 */
final class ObjectLoader
{
    private readonly LifecycleEventManager $lifecycleEventManager;

    public function __construct(
        private readonly DocumentManager $dm,
        private readonly UnitOfWork $uow,
        private readonly HydratorFactory $hydratorFactory,
        EventManager $evm,
    ) {
        $this->lifecycleEventManager = new LifecycleEventManager($dm, $uow, $evm);
    }

    /**
     * Returns the managed document for the given data, hydrating a new one if
     * there is none yet.
     *
     * @param class-string<T>      $className
     * @param array<string, mixed> $data
     * @param T|null               $document
     * @phpstan-param Hints                $hints
     *
     * @return T
     *
     * @template T of object
     */
    public function getOrCreateDocument(string $className, array $data, array &$hints = [], ?object $document = null): object
    {
        $class            = $this->dm->getClassMetadata($className);
        $documentRegistry = $this->dm->getDocumentRegistry();

        // @TODO figure out how to remove this
        $discriminatorValue = null;
        if (isset($class->discriminatorField, $data[$class->discriminatorField])) {
            $discriminatorValue = $data[$class->discriminatorField];
        } elseif (isset($class->defaultDiscriminatorValue)) {
            $discriminatorValue = $class->defaultDiscriminatorValue;
        }

        if ($discriminatorValue !== null) {
            /** @var class-string<T> $className */
            $className =  $class->discriminatorMap[$discriminatorValue] ?? $discriminatorValue;

            $class = $this->dm->getClassMetadata($className);

            unset($data[$class->discriminatorField]);
        }

        if (! empty($hints[Query::HINT_READ_ONLY])) {
            /** @phpstan-var T $document */
            $document = $class->newInstance();
            $this->hydratorFactory->hydrate($document, $data, $hints);

            return $document;
        }

        $isManagedObject = false;
        $serializedId    = null;
        $id              = null;
        if (! $class->isQueryResultDocument) {
            $id              = $class->getDatabaseIdentifierValue($data['_id']);
            $serializedId    = serialize($id);
            $isManagedObject = isset($documentRegistry->getIdentityMap()[$class->name][$serializedId]);
        }

        if ($isManagedObject) {
            /** @phpstan-var T $document */
            $document = $documentRegistry->getIdentityMap()[$class->name][$serializedId];
            if ($this->isUninitializedObject($document)) {
                if ($this->dm->getConfiguration()->isNativeLazyObjectEnabled()) {
                    $class->reflClass->markLazyObjectAsInitialized($document);
                } elseif ($document instanceof InternalProxy) {
                    $document->__setInitialized(true);
                } elseif ($document instanceof GhostObjectInterface) {
                    $document->setProxyInitializer(null);
                } else {
                    throw new RuntimeException(sprintf('Expected uninitialized proxy or ghost object from class "%s"', $document::class));
                }

                $overrideLocalValues = true;
                if ($document instanceof NotifyPropertyChanged) {
                    $document->addPropertyChangedListener($this->uow);
                }
            } else {
                $overrideLocalValues = ! empty($hints[Query::HINT_REFRESH]);
            }

            if ($overrideLocalValues) {
                $data                                                              = $this->hydratorFactory->hydrate($document, $data, $hints);
                $documentRegistry->getOrCreateObjectState($document)->originalData = $data;
            }
        } else {
            if ($document === null) {
                /** @phpstan-var T $document */
                $document = $class->newInstance();
            }

            if (! $class->isQueryResultDocument) {
                $this->uow->registerManaged($document, $id, $data);
            }

            $data = $this->hydratorFactory->hydrate($document, $data, $hints);

            if (! $class->isQueryResultDocument && ! $class->isView()) {
                $documentRegistry->getOrCreateObjectState($document)->originalData = $data;
            }
        }

        return $document;
    }

    /**
     * Initializes (loads) an uninitialized persistent collection of a document.
     *
     * @phpstan-param PersistentCollectionInterface<array-key, object> $collection
     */
    public function loadCollection(PersistentCollectionInterface $collection): void
    {
        if ($collection->getOwner() === null) {
            throw PersistentCollectionException::ownerRequiredToLoadCollection();
        }

        $this->dm->getPersisterRegistry()->getDocumentPersister(get_class($collection->getOwner()))->getCollectionLoader()->loadCollection($collection);
        $this->lifecycleEventManager->postCollectionLoad($collection);
    }

    /** Initializes a lazy loading proxy or persistent collection. */
    public function initializeObject(object $obj): void
    {
        match (true) {
            $obj instanceof InternalProxy => $obj->__load(),
            $obj instanceof GhostObjectInterface => $obj->initializeProxy(),
            $obj instanceof PersistentCollectionInterface => $obj->initialize(),
            PHP_VERSION_ID >= 80400 => $this->dm->getClassMetadata($obj::class)->reflClass->initializeLazyObject($obj),
            default => null,
        };
    }

    public function isUninitializedObject(object $obj): bool
    {
        return match (true) {
            $obj instanceof InternalProxy => ! $obj->__isInitialized(),
            $obj instanceof GhostObjectInterface => ! $obj->isProxyInitialized(),
            $obj instanceof PersistentCollectionInterface => ! $obj->isInitialized(),
            $this->dm->getConfiguration()->isNativeLazyObjectEnabled() => $this->dm->getClassMetadata($obj::class)->reflClass->isUninitializedLazyObject($obj),
            default => false
        };
    }
}
