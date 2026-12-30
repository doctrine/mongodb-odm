# UPGRADE FROM 2.18 to 2.19

## New `ChangeSets\ChangeSet` value object

`UnitOfWork::getChangeSet(object $document): ChangeSet` is a new method
returning a `Doctrine\ODM\MongoDB\ChangeSets\ChangeSet` object describing a
document's pending field changes, as an alternative to the existing
`getDocumentChangeSet(): array`. `getDocumentChangeSet()`'s return shape is
unchanged (`array<string, array{0: mixed, 1: mixed}>`), but the values it
reports for some fields have changed:

- **Change tracking NOTIFY**: the old value reported for a field is now
  always read from the document's original-data snapshot, never from the
  `$oldValue` argument a `propertyChanged()` notification carries. If you
  still use NOTIFY change tracking (deprecated), and rely on
  `getDocumentChangeSet()`/`PreUpdateEventArgs::getOldValue()` reporting
  exactly what your setter passed as the old value rather than the
  document's persisted value, check any code that reads old values for
  NOTIFY-tracked documents.
- An embedded document's change bubbling up to its parent's own changeset
  (a changed embed-one/embed-many child) used to report `[$value, $value]`
  for the parent's association field — the same instance as both old and
  new. It now reports the parent's real original-data snapshot value as the
  old value.

The following previously `@internal` method's signature and behavior also
changed, for anyone calling it directly despite the annotation:

- `UnitOfWork::clearDocumentChangeSet()` now takes the `object $document`
  instead of `int $oid`, and `unset()`s the document's changeset instead of
  replacing it with `[]` — so `isset()`-style checks against the internal
  changeset map now see it as absent afterwards rather than present-but-empty.

## Persisters are no longer held by `UnitOfWork`

- `UnitOfWork::getDocumentPersister()` is deprecated. Repositories can keep
  using the protected `DocumentRepository::getDocumentPersister()` method.
- `UnitOfWork::getCollectionPersister()` is deprecated without replacement.
- The `@internal` methods `getPersistenceBuilder()`, `getCriteriaPreparer()`,
  `getDocumentLoader()` and `setDocumentPersister()` have been removed from
  `UnitOfWork`.

## Document loading has moved out of `UnitOfWork`

- The `@internal` methods `loadCollection()`, `initializeObject()` and
  `isUninitializedObject()` have been removed from `UnitOfWork`. Use
  `DocumentManager::initializeObject()` and
  `DocumentManager::isUninitializedObject()` instead.
- The `UnitOfWork` constructor no longer takes a `HydratorFactory`.

## Regenerate hydrators

Generated hydrators call `@internal` methods that have moved. If you generate
hydrator classes ahead of time, generate them again when upgrading.

## `UnitOfWork::getOrCreateDocument()` is deprecated

Use the new `DocumentManager::getOrCreateDocument()` method, which takes the
same arguments.

## Flushing again after a failed flush

The `DocumentManager` stays usable after `flush()` throws, and several ways of
losing or repeating writes in a subsequent `flush()` have been fixed. See
"Flushing Again After a Failure" in the transactions and concurrency
documentation. If you relied on the previous behavior, note these changes:

- Without a transaction, `flush()` no longer sends the writes that an earlier,
  failed `flush()` already applied. Previously, this could apply increments
  twice, or fail every later `flush()` with a duplicate key error. Those
  documents don't dispatch their `post*` events a second time.
- Documents inserted or upserted before a failing one now dispatch `postPersist`
  during the failed `flush()`.
- Writes of atomic and `set`-strategy collections that failed are now sent by the
  next `flush()`. Previously, they were silently dropped.
- With a transaction, version fields and pending collection changes are restored
  when the transaction is retried or not committed.
- When it is unknown whether a write was applied, for example after a lost
  connection, the next `flush()` throws the new `DocumentsNeedRefreshException`
  until the affected documents are refreshed or detached. Previously, the write
  was sent again. Deletions, updates of versioned documents, and writes that only
  set fields, remove fields or add to a set are still sent again.
- `refresh()` on a document that a failed `flush()` left with pending writes now
  discards all of them, including collection changes. Previously, some could be
  written by the next `flush()`, undoing what another process had written.
- A versioned or lockable document that was already deleted by a write with an
  unknown outcome no longer causes a `LockException` on every later `flush()`.

## `persist()` and `remove()` during a flush are no longer lost

A listener can call `persist()` or `remove()` after `flush()` has moved past the
point where it could still write the document. Such calls were silently
discarded, or, without a transaction, stored a new document with only its
identifier. They are now written by the next `flush()`.

This also applies to a document persisted in `onFlush` without calling
`computeChangeSet()` for it: it used to be stored incompletely in the running
flush, and is now stored completely by the next one.

Relying on this is deprecated: a `flush()` that could not write such a call
triggers a deprecation, and 3.0 will throw instead. Call `persist()` and
`remove()` before `flush()` or after it returns. To have a new document written
by the running flush, call `persist()` and `computeChangeSet()` in `onFlush`.

## `PersistenceBuilder` no longer unschedules collections

Preparing a value with `PersistenceBuilder` (`@internal`) no longer unschedules
the collections it contains. The persisters do so when they write the value.

## `DocumentPersister` has been split up

`DocumentPersister` is `@internal`, but user repositories can reach it through
the protected `DocumentRepository::getDocumentPersister()` method. The following
methods have moved to other `@internal` classes:

- `prepareProjection()`, `prepareSort()`, `prepareFieldName()`,
  `addDiscriminatorToPreparedQuery()`, `addFilterToPreparedQuery()` and
  `prepareQueryOrNewObj()` are now on the object returned by
  `DocumentPersister::getCriteriaPreparer()`.
- `loadCollection()`, `createReferenceManyInverseSideQuery()` and
  `createReferenceManyWithRepositoryMethodCursor()` are now on the object
  returned by `DocumentPersister::getCollectionLoader()`.
- `load()`, `loadAll()`, `refresh()`, `exists()`, `lock()` and `unlock()` are now
  on the object returned by `DocumentPersister::getDocumentLoader()`. `load()`
  only accepts an array of criteria; a scalar identifier or `null` is no longer
  accepted.
