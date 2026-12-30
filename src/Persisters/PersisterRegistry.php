<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB\Persisters;

use Doctrine\ODM\MongoDB\DocumentManager;
use Doctrine\ODM\MongoDB\Hydrator\HydratorFactory;
use Doctrine\ODM\MongoDB\Query\CriteriaPreparer;
use Doctrine\ODM\MongoDB\UnitOfWork;

/**
 * Creates the persisters of a DocumentManager and keeps them for its lifetime.
 *
 * @internal
 */
final class PersisterRegistry
{
    /** @var array<class-string, DocumentPersister> */
    private array $documentPersisters = [];

    private ?CollectionPersister $collectionPersister = null;

    private ?PersistenceBuilder $persistenceBuilder = null;

    public function __construct(
        private readonly DocumentManager $dm,
        private readonly UnitOfWork $uow,
        private readonly HydratorFactory $hydratorFactory,
    ) {
    }

    public function getPersistenceBuilder(): PersistenceBuilder
    {
        return $this->persistenceBuilder ??= new PersistenceBuilder($this->dm, $this->uow);
    }

    /**
     * @param class-string<T> $documentName
     *
     * @return DocumentPersister<T>
     *
     * @template T of object
     */
    public function getDocumentPersister(string $documentName): DocumentPersister
    {
        if (! isset($this->documentPersisters[$documentName])) {
            $class                                   = $this->dm->getClassMetadata($documentName);
            $this->documentPersisters[$documentName] = new DocumentPersister($this->getPersistenceBuilder(), $this->dm, $this->uow, $this->hydratorFactory, $class);
        }

        return $this->documentPersisters[$documentName];
    }

    /**
     * @param class-string<T>      $documentName
     * @param DocumentPersister<T> $persister
     *
     * @template T of object
     */
    public function setDocumentPersister(string $documentName, DocumentPersister $persister): void
    {
        $this->documentPersisters[$documentName] = $persister;
    }

    /**
     * @param class-string<T> $documentName
     *
     * @return DocumentLoader<T>
     *
     * @template T of object
     */
    public function getDocumentLoader(string $documentName): DocumentLoader
    {
        return $this->getDocumentPersister($documentName)->getDocumentLoader();
    }

    /**
     * @param class-string<T> $documentName
     *
     * @return CriteriaPreparer<T>
     *
     * @template T of object
     */
    public function getCriteriaPreparer(string $documentName): CriteriaPreparer
    {
        return $this->getDocumentPersister($documentName)->getCriteriaPreparer();
    }

    public function getCollectionPersister(): CollectionPersister
    {
        return $this->collectionPersister ??= new CollectionPersister($this->dm, $this->getPersistenceBuilder(), $this->uow);
    }
}
