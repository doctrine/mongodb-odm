<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB\Persisters;

use Doctrine\ODM\MongoDB\DocumentManager;
use Doctrine\ODM\MongoDB\Hydrator\HydratorFactory;
use Doctrine\ODM\MongoDB\LockException;
use Doctrine\ODM\MongoDB\Mapping\ClassMetadata;
use Doctrine\ODM\MongoDB\Persisters\Write\WriteOutcome;
use Doctrine\ODM\MongoDB\Query\CriteriaMerger;
use Doctrine\ODM\MongoDB\Query\CriteriaPreparer;
use Doctrine\ODM\MongoDB\Types\Versionable;
use Doctrine\ODM\MongoDB\UnitOfWork;
use MongoDB\Collection;
use MongoDB\Driver\Exception\BulkWriteException;
use MongoDB\Driver\Exception\Exception as DriverException;
use MongoDB\Driver\Session;
use MongoDB\Driver\WriteConcern;
use MongoDB\Driver\WriteError;
use MongoDB\GridFS\Bucket;
use MongoDB\GridFS\Exception\FileNotFoundException;
use stdClass;

use function array_diff_key;
use function array_flip;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_merge;
use function array_slice;
use function array_values;
use function assert;
use function spl_object_id;
use function strpos;
use function trigger_deprecation;

/**
 * The DocumentPersister is responsible for persisting documents.
 *
 * @internal
 *
 * @template T of object = object
 *
 * @phpstan-type CommitOptions array{
 *      fsync?: bool,
 *      safe?: int,
 *      session?: ?Session,
 *      w?: int,
 *      withTransaction?: bool,
 *      writeConcern?: WriteConcern
 * }
 */
final class DocumentPersister
{
    private ?Collection $collection = null;

    private ?Bucket $bucket = null;

    /**
     * Array of queued inserts for the persister to insert.
     *
     * @var array<int, object>
     */
    private array $queuedInserts = [];

    /**
     * Array of queued inserts for the persister to insert.
     *
     * @var array<int, object>
     */
    private array $queuedUpserts = [];

    private CriteriaMerger $cm;

    private CollectionPersister $cp;

    /** @phpstan-var CriteriaPreparer<T> */
    private CriteriaPreparer $criteriaPreparer;

    private CollectionLoader $collectionLoader;

    /** @phpstan-var ShardKeyQueryBuilder<T> */
    private ShardKeyQueryBuilder $shardKeyQueryBuilder;

    /** @phpstan-var DocumentLoader<T> */
    private DocumentLoader $documentLoader;

    /** @phpstan-param ClassMetadata<T> $class */
    public function __construct(
        private PersistenceBuilder $pb,
        private DocumentManager $dm,
        private UnitOfWork $uow,
        private HydratorFactory $hydratorFactory,
        private ClassMetadata $class,
        ?CriteriaMerger $cm = null,
    ) {
        $this->cm                   = $cm ?: new CriteriaMerger();
        $this->cp                   = $this->dm->getPersisterRegistry()->getCollectionPersister();
        $this->criteriaPreparer     = new CriteriaPreparer($this->dm, $this->pb, $this->class, $this->cm);
        $this->collectionLoader     = new CollectionLoader($this->dm, $this->uow, $this->hydratorFactory, $this->criteriaPreparer, $this->cm);
        $this->shardKeyQueryBuilder = new ShardKeyQueryBuilder($this->dm, $this->uow, $this->class, $this->criteriaPreparer);

        if (! $class->isEmbeddedDocument && ! $class->isQueryResultDocument) {
            $this->collection = $dm->getDocumentCollection($class->name);

            if ($class->isFile) {
                $this->bucket = $dm->getDocumentBucket($class->name);
            }
        }

        $this->documentLoader = new DocumentLoader($this->dm, $this->uow, $this->hydratorFactory, $this->class, $this->criteriaPreparer, $this->shardKeyQueryBuilder, $this->collection);
    }

    /** @return array<int, object> */
    public function getInserts(): array
    {
        return $this->queuedInserts;
    }

    public function isQueuedForInsert(object $document): bool
    {
        return isset($this->queuedInserts[spl_object_id($document)]);
    }

    /**
     * Adds a document to the queued insertions.
     * The document remains queued until {@link executeInserts} is invoked.
     */
    public function addInsert(object $document): void
    {
        $this->queuedInserts[spl_object_id($document)] = $document;
    }

    /** @return array<int, object> */
    public function getUpserts(): array
    {
        return $this->queuedUpserts;
    }

    public function isQueuedForUpsert(object $document): bool
    {
        return isset($this->queuedUpserts[spl_object_id($document)]);
    }

    /**
     * Adds a document to the queued upserts.
     * The document remains queued until {@link executeUpserts} is invoked.
     */
    public function addUpsert(object $document): void
    {
        $this->queuedUpserts[spl_object_id($document)] = $document;
    }

    /**
     * Gets the ClassMetadata instance of the document class this persister is
     * used for.
     */
    public function getClassMetadata(): ClassMetadata
    {
        return $this->class;
    }

    /**
     * Gets the CriteriaPreparer instance used by this persister.
     *
     * @internal
     *
     * @phpstan-return CriteriaPreparer<T>
     */
    public function getCriteriaPreparer(): CriteriaPreparer
    {
        return $this->criteriaPreparer;
    }

    /**
     * Executes all queued document insertions.
     *
     * Queued documents without an ID will inserted in a batch and queued
     * documents with an ID will be upserted individually.
     *
     * If no inserts are queued, invoking this method is a NOOP.
     *
     * @phpstan-param CommitOptions $options
     *
     * @throws DriverException
     */
    public function executeInserts(array $options = []): void
    {
        if (! $this->queuedInserts) {
            return;
        }

        $inserts = [];
        $options = $this->getWriteOptions($options);
        foreach ($this->queuedInserts as $oid => $document) {
            [$data, $collections] = $this->pb->build(fn () => $this->pb->prepareInsertData($document));
            $this->uow->unscheduleWrittenCollections($collections);

            // Set the initial version for each insert
            if ($this->class->isVersioned) {
                $versionMapping = $this->class->fieldMappings[$this->class->versionField];
                $nextVersion    = $this->class->propertyAccessors[$this->class->versionField]->getValue($document);
                $type           = $this->class->getFieldType($this->class->versionField);
                assert($type instanceof Versionable);
                if ($nextVersion === null) {
                    $nextVersion = $type->getNextVersion(null);
                    $this->setVersion($document, $nextVersion);
                }

                $data[$versionMapping['name']] = $type->convertToDatabaseValue($nextVersion);
            }

            $inserts[] = $data;
        }

        try {
            try {
                assert($this->collection instanceof Collection);
                $this->collection->insertMany($inserts, $options);
            } catch (DriverException $e) {
                $this->recordFailedInserts($e, $options);

                throw $e;
            }

            foreach ($this->queuedInserts as $document) {
                $this->uow->recordWrite($document, false);
            }

            /* All collections except for ones using addToSet have already been
             * saved. We have left these to be handled separately to avoid checking
             * collection for uniqueness on PHP side.
             */
            foreach ($this->queuedInserts as $document) {
                $this->handleCollections($document, $options);
                $this->uow->recordWrite($document, true);
            }
        } finally {
            $this->queuedInserts = [];
        }
    }

    /** @param array<string, mixed> $options */
    private function recordFailedInserts(DriverException $exception, array $options): void
    {
        $documents = array_values($this->queuedInserts);

        if (WriteOutcome::isUnknown($exception)) {
            foreach ($documents as $document) {
                $this->uow->recordUnknownWrite($document);
            }

            return;
        }

        if (! $exception instanceof BulkWriteException) {
            return;
        }

        $result = $exception->getWriteResult();

        if ($options['ordered'] ?? true) {
            // Ordered inserts stop at the first failure
            $written = array_slice($documents, 0, $result->getInsertedCount());
        } elseif ($result->getWriteErrors()) {
            $failed  = array_map(static fn (WriteError $error) => $error->getIndex(), $result->getWriteErrors());
            $written = array_diff_key($documents, array_flip($failed));
        } else {
            return;
        }

        foreach ($written as $document) {
            $this->uow->recordWrite($document, false);
        }
    }

    /**
     * Executes all queued document upserts.
     *
     * Queued documents with an ID are upserted individually.
     *
     * If no upserts are queued, invoking this method is a NOOP.
     *
     * @phpstan-param CommitOptions $options
     */
    public function executeUpserts(array $options = []): void
    {
        if (! $this->queuedUpserts) {
            return;
        }

        $options = $this->getWriteOptions($options);
        try {
            foreach ($this->queuedUpserts as $oid => $document) {
                $this->executeUpsert($document, $options);

                $this->uow->recordWrite($document, false);
                $this->handleCollections($document, $options);
                $this->uow->recordWrite($document, true);
                unset($this->queuedUpserts[$oid]);
            }
        } finally {
            $this->queuedUpserts = [];
        }
    }

    private function recordFailedWrite(object $document, BulkWriteException $exception): void
    {
        if (! WriteOutcome::isUnknown($exception)) {
            return;
        }

        $this->uow->recordUnknownWrite($document);
    }

    /**
     * Executes a single upsert in {@link executeUpserts}
     *
     * @param array<string, mixed> $options
     */
    private function executeUpsert(object $document, array $options): void
    {
        $options['upsert'] = true;
        $criteria          = $this->shardKeyQueryBuilder->getQueryForDocument($document);

        [$data, $collections] = $this->pb->build(fn () => $this->pb->prepareUpsertData($document));
        $this->uow->unscheduleWrittenCollections($collections);

        // Set the initial version for each upsert
        if ($this->class->isVersioned) {
            $versionMapping = $this->class->fieldMappings[$this->class->versionField];
            $nextVersion    = $this->class->propertyAccessors[$this->class->versionField]->getValue($document);
            $type           = $this->class->getFieldType($this->class->versionField);
            assert($type instanceof Versionable);
            if ($nextVersion === null) {
                $nextVersion = $type->getNextVersion(null);
                $this->setVersion($document, $nextVersion);
            }

            $data['$set'][$versionMapping['name']] = $type->convertToDatabaseValue($nextVersion);
        }

        foreach (array_keys($criteria) as $field) {
            unset($data['$set'][$field]);
            unset($data['$inc'][$field]);
            unset($data['$setOnInsert'][$field]);
        }

        // Do not send empty update operators
        foreach (['$set', '$inc', '$setOnInsert'] as $operator) {
            if (! empty($data[$operator])) {
                continue;
            }

            unset($data[$operator]);
        }

        /* If there are no modifiers remaining, we're upserting a document with
         * an identifier as its only field. Since a document with the identifier
         * may already exist, the desired behavior is "insert if not exists" and
         * NOOP otherwise. MongoDB 2.6+ does not allow empty modifiers, so $set
         * the identifier to the same value in our criteria.
         *
         * This will fail for versions before MongoDB 2.6, which require an
         * empty $set modifier. The best we can do (without attempting to check
         * server versions in advance) is attempt the 2.6+ behavior and retry
         * after the relevant exception.
         *
         * See: https://jira.mongodb.org/browse/SERVER-12266
         */
        if (empty($data)) {
            $retry = true;
            $data  = ['$set' => ['_id' => $criteria['_id']]];
        }

        assert($this->collection instanceof Collection);
        try {
            try {
                $this->collection->updateOne($criteria, $data, $options);
            } catch (BulkWriteException $e) {
                if (empty($retry) || strpos($e->getMessage(), 'Mod on _id not allowed') === false) {
                    throw $e;
                }

                $this->collection->updateOne($criteria, ['$set' => new stdClass()], $options);
            }
        } catch (BulkWriteException $e) {
            // An upsert does not check the version, so repeating it could overwrite a newer one
            if ($this->class->isVersioned || ! WriteOutcome::canRepeat($data)) {
                $this->recordFailedWrite($document, $e);
            }

            throw $e;
        }
    }

    /**
     * Updates the already persisted document if it has any new changesets.
     *
     * @phpstan-param CommitOptions $options
     *
     * @throws LockException
     */
    public function update(object $document, array $options = []): void
    {
        [$update, $collections] = $this->pb->build(fn () => $this->pb->prepareUpdateData($document));
        $this->uow->unscheduleWrittenCollections($collections);

        $query = $this->shardKeyQueryBuilder->getQueryForDocument($document);

        foreach (array_keys($query) as $field) {
            unset($update['$set'][$field]);
        }

        if (empty($update['$set'])) {
            unset($update['$set']);
        }

        // Include versioning logic to set the new version value in the database
        // and to ensure the version has not changed since this document object instance
        // was fetched from the database
        $nextVersion = null;
        if ($this->class->isVersioned) {
            $versionMapping = $this->class->fieldMappings[$this->class->versionField];
            $currentVersion = $this->class->propertyAccessors[$this->class->versionField]->getValue($document);
            $type           = $this->class->getFieldType($this->class->versionField);
            assert($type instanceof Versionable);
            $nextVersion                             = $type->getNextVersion($currentVersion);
            $update['$set'][$versionMapping['name']] = $type->convertToDatabaseValue($nextVersion);
            $query[$versionMapping['name']]          = $type->convertToDatabaseValue($currentVersion);
        }

        if (! empty($update)) {
            // Include locking logic so that if the document object in memory is currently
            // locked then it will remove it, otherwise it ensures the document is not locked.
            if ($this->class->isLockable) {
                $isLocked    = $this->class->propertyAccessors[$this->class->lockField]->getValue($document);
                $lockMapping = $this->class->fieldMappings[$this->class->lockField];
                if ($isLocked) {
                    $update['$unset'] = [$lockMapping['name'] => true];
                } else {
                    $query[$lockMapping['name']] = ['$exists' => false];
                }
            }

            $options = $this->getWriteOptions($options);

            assert($this->collection instanceof Collection);
            try {
                $result = $this->collection->updateOne($query, $update, $options);
            } catch (BulkWriteException $e) {
                // The lock check needs the write to modify the document, which a repeated one does not
                $canRepeat = ! $this->class->isLockable && WriteOutcome::canRepeat($update);
                if (! $canRepeat && ! $this->uow->isSafeToResend($document)) {
                    $this->recordFailedWrite($document, $e);
                }

                throw $e;
            }

            if (($this->class->isVersioned || $this->class->isLockable) && $result->getModifiedCount() !== 1) {
                throw LockException::lockFailed($document);
            }

            if ($this->class->isVersioned) {
                $this->setVersion($document, $nextVersion);
            }

            $this->uow->recordWrite($document, false);
        }

        $this->handleCollections($document, $options);
        $this->uow->recordWrite($document, true);
    }

    /**
     * Removes document from mongo
     *
     * @phpstan-param CommitOptions $options
     *
     * @throws LockException
     */
    public function delete(object $document, array $options = []): void
    {
        if ($this->bucket instanceof Bucket) {
            $documentIdentifier = $this->dm->getDocumentRegistry()->getDocumentIdentifier($document);
            $databaseIdentifier = $this->class->getDatabaseIdentifierValue($documentIdentifier);

            try {
                $this->bucket->delete($databaseIdentifier);
            } catch (FileNotFoundException $e) {
                if (! $this->uow->isExistenceUnconfirmed($document)) {
                    throw $e;
                }
            } catch (BulkWriteException $e) {
                $this->recordFailedDeletion($document, $e);

                throw $e;
            }

            return;
        }

        $query = $this->shardKeyQueryBuilder->getQueryForDocument($document);

        if ($this->class->isLockable) {
            $query[$this->class->lockField] = ['$exists' => false];
        }

        $options = $this->getWriteOptions($options);

        assert($this->collection instanceof Collection);
        try {
            $result = $this->collection->deleteOne($query, $options);
        } catch (BulkWriteException $e) {
            $this->recordFailedDeletion($document, $e);

            throw $e;
        }

        if ((! $this->class->isVersioned && ! $this->class->isLockable) || $result->getDeletedCount()) {
            return;
        }

        // Nothing to delete is expected if an earlier write may have done it already
        if ($this->uow->isExistenceUnconfirmed($document) && ! $this->getDocumentLoader()->exists($document)) {
            return;
        }

        throw LockException::lockFailed($document);
    }

    private function recordFailedDeletion(object $document, BulkWriteException $exception): void
    {
        if (! WriteOutcome::isUnknown($exception)) {
            return;
        }

        $this->uow->recordUnknownDeletion($document);
    }

    /**
     * Gets the CollectionLoader instance used by this persister.
     *
     * @internal
     */
    public function getCollectionLoader(): CollectionLoader
    {
        return $this->collectionLoader;
    }

    /**
     * Gets the DocumentLoader instance used by this persister.
     *
     * @internal
     *
     * @phpstan-return DocumentLoader<T>
     */
    public function getDocumentLoader(): DocumentLoader
    {
        return $this->documentLoader;
    }

    private function setVersion(object $document, mixed $version): void
    {
        $accessor        = $this->class->propertyAccessors[$this->class->versionField];
        $previousVersion = $accessor->getValue($document);

        $accessor->setValue($document, $version);

        $this->uow->onTransactionRollback(static function () use ($accessor, $document, $previousVersion): void {
            $accessor->setValue($document, $previousVersion);
        });
    }

    /** @param array<string, mixed> $options */
    private function handleCollections(object $document, array $options): void
    {
        // Collection deletions (deletions of complete collections)
        $collections = [];
        foreach ($this->uow->getScheduledCollections($document) as $coll) {
            if (! $this->uow->isCollectionScheduledForDeletion($coll)) {
                continue;
            }

            $collections[] = $coll;
        }

        if (! empty($collections)) {
            $this->cp->delete($document, $collections, $options);
        }

        // Collection updates (deleteRows, updateRows, insertRows)
        $collections = [];
        foreach ($this->uow->getScheduledCollections($document) as $coll) {
            if (! $this->uow->isCollectionScheduledForUpdate($coll)) {
                continue;
            }

            $collections[] = $coll;
        }

        if (empty($collections)) {
            return;
        }

        $this->cp->update($document, $collections, $options);
    }

    /**
     * @phpstan-param CommitOptions $options
     *
     * @phpstan-return CommitOptions
     */
    private function getWriteOptions(array $options = []): array
    {
        $defaultOptions  = $this->dm->getConfiguration()->getDefaultCommitOptions();
        $documentOptions = [];
        if ($this->class->hasWriteConcern()) {
            $documentOptions['writeConcern'] = new WriteConcern($this->class->getWriteConcern());
        }

        $writeOptions = array_merge($defaultOptions, $documentOptions, $options);
        if (array_key_exists('w', $writeOptions)) {
            trigger_deprecation(
                'doctrine/mongodb-odm',
                '2.2',
                'The "w" option as commit option is deprecated, please pass "%s" object in "writeConcern" option.',
                WriteConcern::class,
            );
            $writeOptions['writeConcern'] = new WriteConcern($writeOptions['w']);
            unset($writeOptions['w']);
        }

        return $this->isInTransaction($options)
            ? $this->uow->stripTransactionOptions($writeOptions)
            : $writeOptions;
    }

    /** @param array<string, mixed> $options */
    private function isInTransaction(array $options): bool
    {
        if (! isset($options['session'])) {
            return false;
        }

        $session = $options['session'];
        if (! $session instanceof Session) {
            return false;
        }

        return $session->isInTransaction();
    }
}
