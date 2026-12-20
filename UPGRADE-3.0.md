# UPGRADE FROM 2.x to 3.0

## Composer

Composer version 1 is no longer supported. Please upgrade to Composer 2.

## Aggregation

The new `Doctrine\ODM\MongoDB\Aggregation\Builder::getAggregation()` method
returns an `Doctrine\ODM\MongoDB\Aggregation\Aggregation` instance, comparable
to the `Query` class.

The `Doctrine\ODM\MongoDB\Aggregation\Builder::execute()` method was removed.

## ID generators

The `Doctrine\ODM\MongoDB\Id\AbstractIdGenerator` class has been removed. Custom
ID generators must implement the `Doctrine\ODM\MongoDB\Id\IdGenerator`
interface.

The `Doctrine\ODM\MongoDB\Id\UuidGenerator` class has been removed. Use a custom
generator to generate string UUIDs. For more efficient storage of UUIDs, use the
`Doctrine\ODM\MongoDB\Types\BinaryUuidType` type in combination with the
`Doctrine\ODM\MongoDB\Id\SymfonyUuidGenerator` generator.

## Custom identifier types

The ODM no longer converts identifiers twice, so `Type::convertToPHPValue()` of
an identifier type always receives the database representation. Previously,
`DocumentManager::getReference()`, `DocumentManager::getPartialReference()` and
persistence with a generated identifier called `convertToPHPValue()` with an
already-converted PHP value, which failed for types that do not accept it. Consequently:

- `DocumentManager::getReference()` and `DocumentManager::getPartialReference()`
  expect the identifier in its PHP representation, like `find()`. A database
  value passed by mistake is now converted with
  `Type::convertToDatabaseValue()` first, which may throw for invalid values.
- `UnitOfWork::registerManaged()` (internal) expects the identifier in its
  database representation and forwards it to
  `ClassMetadata::setIdentifierValue()` unchanged, which converts it once.
- The value returned by an identifier generator is converted with
  `Type::convertToDatabaseValue()`, which must therefore accept the output of
  the generator configured for the class.

## Strong typing

Native type hints have been introduced throughout the codebase. As a result, several
methods signatures have changed, including but not limited to `Types` and `Mapping` namespaces.

## Metadata
The `Doctrine\ODM\MongoDB\Mapping\ClassMetadata` class has been marked final and
will no longer be extendable.

The `boolean`, `integer`, and `int_id` mapping types have been removed. Use the
`bool`, `int`, and `int` types, respectively. These types behave exactly the
same.

The `Int64Type` no longer extends `IntType`.

The `NOTIFY` change tracking policy has been removed, we suggest switching to
`DEFERRED_EXPLICIT` instead. Consequentially `ClassMetadata::isChangeTrackingNotify` 
and `ClassMetadata::CHANGETRACKING_NOTIFY` have been removed as well. `UnitOfWork`
no longer implements the `PropertyChangedListener` interface.

The `COLLECTION_PER_CLASS` inheritance type, deprecated in 2.17, has been
removed. Every document class is already mapped to its own collection, so this
type provided no additional behavior. Remove the `InheritanceType`
attribute/annotation (or the `inheritance-type` XML attribute) from the affected
classes. Consequentially `ClassMetadata::isInheritanceTypeCollectionPerClass()`
and `ClassMetadata::INHERITANCE_TYPE_COLLECTION_PER_CLASS` have been removed.
Mapping a class with this inheritance type now throws a `MappingException`.

`AttributeDriver` and `AnnotationDriver` no longer extend an abstract 
`AnnotationDriver` class defined in `doctrine/persistence` (or in ODM's 
compatibility layer)

## Proxy Classes replaced by Native Lazy Objects

The proxy system based on generated proxy classes has been replaced by
native PHP lazy objects. The proxy classes don't exist anymore and don't
need to be generated.

The following methods have been removed from `Doctrine\ODM\MongoDB\Configuration`:
- `setUseLazyGhostObject` and `isLazyGhostObjectEnabled`,
- `setUseNativeLazyObject` and `isNativeLazyObjectEnabled`,
- `setProxyDir` and `getProxyDir`,
- `setProxyNamespace` and `getProxyNamespace`,
- `setAutoGenerateProxyClasses` and `getAutoGenerateProxyClasses`,
- `getProxyManagerConfiguration`,
- `buildGhostObjectFactory`.

The `Doctrine\ODM\MongoDB\Proxy\Resolver\ClassNameResolver` interface has been
dropped in favor of the `Doctrine\Persistence\Mapping\ProxyClassNameResolver`
interface.

The `getClassNameResolver` method in `DocumentManager` has been removed. To
retrieve the mapped class name for any object or class string, fetch metadata
for the class and read the class using `$metadata->getName()`. The metadata
layer is aware of these proxy namespace changes and how to resolve them, so
users should always go through the metadata layer to retrieve mapped class
names.

## Clearing all documents of a specific class

Clearing all documents of a given class with `DocumentManager::clear(Document::class)`
has been removed. Use `DocumentManager::detach` passing documents to be detached
to retain the functionality.

`Doctrine\ODM\MongoDB\Event\OnClearEventArgs`' methods `getDocumentClass` and 
`clearsAllDocuments` have been removed.

## Remove `doctrine/cache` dependency

The `doctrine/cache` library is deprecated and archived, superseded by [PSR-6](https://www.php-fig.org/psr/psr-6/).
The methods `Configuration::getMetadataCacheImpl()` and `Configuration::setMetadataCacheImpl()`
have been removed in favor of `Configuration::getMetadataCache()` and
`Configuration::setMetadataCache()`, respectively.

```diff
- $dm->getConfiguration()->getMetadataCacheImpl();
+ $dm->getConfiguration()->getMetadataCache();
```

## Types

The static methods of `Doctrine\ODM\MongoDB\Types\Type` have been removed. Use a
`Doctrine\ODM\MongoDB\Types\TypeRegistry` or the type provider of the
`Configuration` instead:

- `Type::getType()` → `TypeProvider::get()`
- `Type::hasType()` → `TypeProvider::has()`
- `Type::addType()`, `Type::registerType()` and `Type::overrideType()` → `TypeRegistry::register()`
- `Type::getTypesMap()` → iterate over the `TypeProvider`
- `Type::getTypeFromPHPVariable()` → `DocumentManager::getTypeGuesser()->guessTypeFromValue()`
- `Type::convertPHPToDatabaseValue()` → `DocumentManager::getTypeGuesser()->convertToDatabaseValue()`

The shared type registry has been removed as well. `Configuration::getTypeProvider()`
returns a `TypeRegistry` owned by the configuration when no provider is injected.
`Configuration::setTypeProvider()` can be called until the provider is first
used. It throws a `LogicException` once the provider is in use.

The configured provider is available from the document manager:

```php
$typeProvider = $dm->getConfiguration()->getTypeProvider();
```

To use custom types, build a `TypeRegistry` and pass it to the configuration
before creating the document manager:

```php
$typeRegistry = new TypeRegistry([
    'custom_type' => CustomType::class,
]);

$configuration = new Configuration();
$configuration->setTypeProvider($typeRegistry);
```

`ClassMetadata` no longer creates a default type provider. `ClassMetadataFactory`
injects the one from the `Configuration`. When creating a `ClassMetadata`
instance manually, call `setTypeProvider()` before mapping fields or resolving
types.

This includes metadata returned by an `onClassMetadataNotFound` listener. Those
instances bypass `initializeReflection()` and `wakeupReflection()`, so the
listener must inject the provider itself:

```php
$metadata = new ClassMetadata(SomeClass::class);
$metadata->setTypeProvider(
    $eventArgs->getDocumentManager()->getConfiguration()->getTypeProvider(),
);
$eventArgs->setFoundMetadata($metadata);
```

Custom types can no longer rely on the `$typeIdentifier` variable in the code
returned by `Type::closureToPHP()`. The type is resolved from the field mapping
instead, through `$this->class->getFieldType($fieldName)`.

## `ClosureToPHP` in custom types

The `Doctrine\ODM\MongoDB\Types\ClosureToPHP` trait has been removed. The default
implementation of `Type::closureToPHP()` calls `convertToPHPValue()` on the type
class, which is what the trait provided. If you have custom types that use the
trait, remove the `use ClosureToPHP;` statement.

## Persistent Collections

The return type of `PersistentCollection::add()` has changed from `true` to `void`.
