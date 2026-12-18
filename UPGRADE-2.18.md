# UPGRADE FROM 2.17 to 2.18

## PHP 8.2 is required

The library now requires PHP 8.2. Recent versions of `ext-mongodb` require PHP
8.2, so PHP 8.1 can no longer be supported.

## Removed previously internal, deprecated `UnitOfWork` methods

The following methods, previously marked `@internal` have been removed from
`UnitOfWork`:

- `setParentAssociation()`
- `getParentAssociation()`
- `removeFromIdentityMap()`
- `getById()`
- `isInIdentityMap()`
- `containsId()`
- `getIdentityMap()`
- `setOriginalDocumentProperty()`
- `size()`

These methods were internal implementation details of the `UnitOfWork` and
were never intended for public use outside of the library itself. Their
functionality now lives on `Doctrine\ODM\MongoDB\Registry\DocumentRegistry`,
obtained via `DocumentManager::getDocumentRegistry()`:

```php
$registry = $documentManager->getDocumentRegistry();

$registry->isInIdentityMap($classMetadata, $document);
$registry->getById($id, $classMetadata);
$registry->containsId($id, $rootClassName);
$registry->getIdentityMap();
$registry->setOriginalDocumentProperty($document, $property, $value);
$registry->setParentAssociation($document, $mapping, $parent, $field);
$registry->getParentAssociation($document);
$registry->removeFromIdentityMap($classMetadata, $document);
```

Note that the document registry is also an implementation detail of the ODM not
designed for public use, and is thus marked as `@internal`. We do not provide
backward compatibility guarantees for internal code.

`UnitOfWork::size()` is replaced by `DocumentRegistry::count()` (the class
implements `Countable`, so `count($registry)` also works).

Note that `getParentAssociation()` now returns a
`Doctrine\ODM\MongoDB\Registry\ParentAssociation` object (with `mapping`,
`parent`, and `field` properties) instead of a `[$mapping, $parent, $field]`
array.

## Sort orders accept the `SortDirection` enum

Every sort order, in the Query Builder and the Aggregation Builder, now accepts
the global `SortDirection` enum in addition to the existing `asc`/`desc`
strings and `1`/`-1` integers:

```php
$qb->sort('createdAt', SortDirection::Descending);
```

The enum is provided natively by PHP 8.6, and the `symfony/polyfill-php86`
package provides it for PHP 8.1 and later.

## Invalid sort values now throw

Sort values are now validated centrally. Any value other than `1`, `-1`, the
`asc`/`desc` strings, a `SortDirection` case, an allowed `$meta` keyword or a
`$meta` expression throws an `InvalidArgumentException` naming the field.
Values that previously produced a silently wrong sort or a server error now
fail fast.

## Aggregation `$sort` stage meta keywords

The aggregation `$sort` stage now accepts the `searchScore` and
`vectorSearchScore` keywords as `$meta` expressions, in addition to
`textScore`. For example, `searchScore` was previously converted to a `-1`
direction and now produces the correct `$meta` expression.

## Query Builder `$meta` keywords

The Query Builder `sort()` also accepts the `textScore` keyword. It is
converted into a `$meta` expression, consistent with the sort `find()`
supports.

## `TypeRegistry` replaces `Type` static methods

A new `Doctrine\ODM\MongoDB\Types\TypeRegistry` class has been introduced
to manage custom types. The static methods of `Doctrine\ODM\MongoDB\Types\Type`
are deprecated and will be removed in MongoDB ODM 3.0:
- `Type::getType($name)` → `TypeRegistry::get($name)`
- `Type::hasType($name)` → `TypeRegistry::has($name)`
- `Type::addType($name, $class)` → `TypeRegistry::register($name, $class)`
- `Type::registerType($name, $class)` → `TypeRegistry::register($name, $class)`
- `Type::overrideType($name, $class)` → `TypeRegistry::register($name, $class)`
- `Type::getTypesMap()` → iterate over the `TypeRegistry`
- `Type::getTypeFromPHPVariable($value)` → `DocumentManager::getTypeGuesser()->guessTypeFromValue($value)`
- `Type::convertPHPToDatabaseValue($value)` → `DocumentManager::getTypeGuesser()->convertToDatabaseValue($value)`

You can set and get the type registry on `Doctrine\ODM\MongoDB\Configuration`
using `getTypeProvider()` and `setTypeProvider()`. Types registered on a registry
are scoped to the `DocumentManager` instances built from that `Configuration`,
instead of being global to the process. The registry can only be set once. A
second call to `setTypeProvider()` throws a `LogicException`, to avoid leaving
already loaded metadata pointing at the previous registry.

```php
use Doctrine\ODM\MongoDB\Configuration;
use Doctrine\ODM\MongoDB\Types\TypeRegistry;

$config = new Configuration();
$config->setTypeProvider(new TypeRegistry([
    'date_with_timezone' => new DateTimeWithTimezoneType(),
]));
```

`Configuration::setTypeProvider()` accepts, and `getTypeProvider()` returns, any
`Doctrine\ODM\MongoDB\Types\TypeProvider`. The interface only requires `get()`,
`has()` and being traversable, so `TypeRegistry` can be replaced by your own
implementation. `TypeRegistry` itself is `final`.

A `TypeRegistry` always contains the built-in types. Types passed to the constructor,
by instance or by class name, are registered on top and override the built-in type of
the same name. Passing a `Symfony\Contracts\Service\ServiceProviderInterface` resolves
types lazily, on first use. The service ID is the type name, and `getProvidedServices()`
lists the types the provider exposes:

```php
$registry = new TypeRegistry($serviceProvider);
```

To access the type of a mapped field, use the `ClassMetadata::getFieldType()` method.

## Immutable values are compared through their database representation

When the value of a mapped field is replaced by another instance and the
original value is immutable, the ODM compares the database representation of
both values, obtained with the field type's `convertToDatabaseValue()` method.
Replacing an immutable value with an equal one no longer triggers an update.

Immutable values are instances of exactly `DateTimeImmutable`, `BcMath\Number`
and the BSON classes `Binary`, `Decimal128`, `Document`, `Int64`, `Javascript`,
`MaxKey`, `MinKey`, `ObjectId`, `Regex`, `Timestamp` and `UTCDateTime`.
Subclasses, such as `CarbonImmutable`, are not included.

Any other object, including `DateTime`, and arrays are compared by identity: the
document and the snapshot of its original data hold the same instance, so a
modification made in place is not detected, and assigning another instance is
always a change.

### `date` fields holding `DateTime`

`date` fields are no longer handled specifically; a `DateTime` value is compared
like any other mutable object:

- The hydrator no longer assigns a copy of the date to the document. Modifying
  the date in place, e.g. `$document->getCreatedAt()->modify('+1 day')`, is no
  longer detected, even right after the document was loaded. Assign a new
  instance instead, or map the field with `date_immutable`. In 2.17 such a
  modification was only detected on the first flush after loading the document;
  it was not detected on documents persisted in the same unit of work, nor after
  a flush.
- Modifying a date in place and then assigning a copy of it is now always
  detected. In 2.17 this update was skipped on documents persisted or flushed in
  the same unit of work.
- Replacing a `DateTime` with another instance holding the same value, directly,
  through `merge()` or through deserialization, now triggers an update that sets
  the same value.

Hydrator classes generated by a previous version still copy dates and cause an
unnecessary update on every flush. Regenerate them (e.g. clear the hydrator
directory or run `odm:generate:hydrators`) when upgrading.

## Identity map identifier collisions are deprecated

Adding a different document to the identity map with an already mapped
identifier now triggers a deprecation, and will throw in 3.0. Enable
`Configuration::setRejectIdCollisionInIdentityMap(true)` to throw a
`Doctrine\ODM\MongoDB\DocumentIdentityCollisionException` now.

## Default values of missing fields are restored for lazy objects

Lazy ghost and ProxyManager proxies unset the properties of the document to
intercept reads. When a document loaded through a reference was hydrated, a
mapped property whose field was missing from the database stayed uninitialized,
even when the property declared a default value. Accessing it threw an `Error`.

Generated hydrators now restore the declared default values of mapped
properties when a lazy ghost or ProxyManager proxy is hydrated, to match native
lazy objects. Native lazy objects are not affected: they already restored these
values. Regular document loads and partial projections are unchanged.

Flushing a document hydrated through a proxy therefore stores the default value
of fields missing from the database. Direct `find()` and native lazy objects
already behaved this way.
