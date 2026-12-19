Basic Mapping
=============

This chapter explains the basic mapping of objects and properties.
Mapping of references and embedded documents will be covered in the
next chapter "Reference Mapping".

Mapping Drivers
---------------

Doctrine provides several different ways for specifying object
document mapping metadata:

-  `Attributes <attributes-reference>`_
-  `XML <xml-mapping>`_
-  Raw PHP Code

.. note::

    If you're wondering which mapping driver gives the best performance, the
    answer is: None. Once the metadata of a class has been read from the source
    (Attributes or XML) it is stored in an instance of the
    ``Doctrine\ODM\MongoDB\Mapping\ClassMetadata`` class and these instances are
    stored in the metadata cache. Therefore all drivers perform equally well at
    runtime.

    ``ClassMetadata`` instances must always be loaded through
    ``ClassMetadataFactory``, which restores runtime dependencies (such as the
    ``TypeRegistry``) after deserialization. Deserializing a ``ClassMetadata``
    instance directly is not supported.

Introduction to Attributes
--------------------------

`PHP attributes <https://www.php.net/language.attributes.overview>`_
are a PHP 8+ feature that provides a native way to add metadata to classes,
methods, properties, and other language constructs. They replace doctrine
annotations by offering a standardized approach to metadata, eliminating
the need for the separate parsing library required by annotations.

In this documentation we follow the `PER Coding Style <https://www.php-fig.org/per/coding-style/#12-attributes>`_
for attributes. We use named arguments for attributes as the names of their
constructor arguments are covered by Doctrine Backward-Compatibility promise.

.. note::

    Doctrine Annotations are deprecated. You can migrate to PHP Attributes
    automatically `using Rector <https://getrector.com/blog/how-to-upgrade-annotations-to-attributes>`_.

Persistent classes
------------------

In order to mark a class for object-relational persistence it needs
to be designated as a document. This can be done through the
``#[Document]`` marker attribute.

.. configuration-block::

    .. code-block:: php

        <?php

        namespace Documents;

        use Doctrine\ODM\MongoDB\Mapping\Attribute as ODM;

        #[ODM\Document]
        class User
        {
        }

    .. code-block:: xml

        <?xml version="1.0" encoding="UTF-8"?>
        <doctrine-mongo-mapping xmlns="http://doctrine-project.org/schemas/odm/doctrine-mongo-mapping"
                          xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
                          xsi:schemaLocation="http://doctrine-project.org/schemas/odm/doctrine-mongo-mapping
                          http://doctrine-project.org/schemas/odm/doctrine-mongo-mapping.xsd">
            <document name="Documents\User">
            </document>
        </doctrine-mongo-mapping>

By default, the document will be persisted to a database named
doctrine and a collection with the same name as the class name. In
order to change that, you can use the ``db`` and ``collection``
option as follows:

.. configuration-block::

    .. code-block:: php

        <?php

        namespace Documents;

        use Doctrine\ODM\MongoDB\Mapping\Attribute as ODM;

        #[ODM\Document(db: 'my_db', collection: 'users')]
        class User
        {
        }

    .. code-block:: xml

        <?xml version="1.0" encoding="UTF-8"?>
        <doctrine-mongo-mapping xmlns="http://doctrine-project.org/schemas/odm/doctrine-mongo-mapping"
                          xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
                          xsi:schemaLocation="http://doctrine-project.org/schemas/odm/doctrine-mongo-mapping
                          http://doctrine-project.org/schemas/odm/doctrine-mongo-mapping.xsd">
            <document name="Documents\User" db="my_db" collection="users">
            </document>
        </doctrine-mongo-mapping>

Now instances of ``Documents\User`` will be persisted into a
collection named ``users`` in the database ``my_db``.

If you want to omit the ``db`` argument you can configure the default database
to use with the ``setDefaultDB()`` method:

.. code-block:: php

    <?php

    $config->setDefaultDB('my_db');

.. _doctrine_mapping_types:

Doctrine Mapping Types
----------------------

A Doctrine Mapping Type defines the mapping between a PHP type and
a MongoDB type. You can even :doc:`write your own custom mapping types <custom-mapping-types>`.

Here is a quick overview of the built-in mapping types:

-  ``bin``
-  ``bin_bytearray``
-  ``bin_custom``
-  ``bin_func``
-  ``bin_md5``
-  ``bin_uuid``
-  ``bool``
-  ``collection``
-  ``custom_id``
-  ``date``
-  ``date_immutable``
-  ``decimal128``
-  ``file``
-  ``float``
-  ``hash``
-  ``id``
-  ``int``
-  ``int64``
-  ``key``
-  ``object_id``
-  ``raw``
-  ``string``
-  ``timestamp``
-  ``uuid``
-  ``vector_float32``
-  ``vector_int8``
-  ``vector_packed_bit``

You can read more about the available MongoDB types on `php.net <https://www.php.net/mongodb.bson>`_.

.. note::

    The Doctrine mapping types are used to convert the local PHP types to the MongoDB types
    when persisting so that your domain is not bound to MongoDB-specific types. For example a
    DateTime instance may be converted to ``MongoDB\BSON\UTCDateTime`` when you persist your
    documents, and vice versa during hydration.

Generally, the name of each built-in mapping type hints as to how the value will be converted.
This list explains some of the less obvious mapping types:

-  ``bin``: ``string`` to ``MongoDB\BSON\Binary`` instance with a "generic" type (default)
-  ``bin_bytearray``: ``string`` to ``MongoDB\BSON\Binary`` instance with a "byte array" type
-  ``bin_custom``: ``string`` to ``MongoDB\BSON\Binary`` instance with a "custom" type
-  ``bin_func``: ``string`` to ``MongoDB\BSON\Binary`` instance with a "function" type
-  ``bin_md5``: ``string`` to ``MongoDB\BSON\Binary`` instance with a "md5" type
-  ``bin_uuid``: ``string`` to ``MongoDB\BSON\Binary`` instance with a "uuid" type
-  ``collection``: numerically indexed array to MongoDB array
-  ``date``: DateTime to ``MongoDB\BSON\UTCDateTime``
-  ``date_immutable``: DateTimeImmutable to ``MongoDB\BSON\UTCDateTime``
-  ``decimal128``: ``string`` to ``MongoDB\BSON\Decimal128``, requires ``ext-bcmath``
-  ``hash``: associative array to MongoDB object
-  ``id``: ``string`` to ObjectId by default, but other formats are possible
-  ``timestamp``: ``string`` to ``MongoDB\BSON\Timestamp``
-  ``raw``: any type
-  ``uuid``: `Symfony UID <https://symfony.com/doc/current/components/uid.html>`_ to ``MongoDB\BSON\Binary`` instance with a "uuid" type
-  ``vector_float32``: list of floats to ``MongoDB\BSON\Binary`` instance with vector type "Float32"
-  ``vector_int8``: list of integers to ``MongoDB\BSON\Binary`` instance with vector type "Int8"
-  ``vector_packed_bit``: list of booleans to ``MongoDB\BSON\Binary`` instance with vector type "PackedBit"

.. note::

    If you are using the hash type, values within the associative array are
    passed to MongoDB directly, without being prepared. Only formats suitable for
    the Mongo driver should be used. If your hash contains values which are not
    suitable you should either use an embedded document or use formats provided
    by the MongoDB driver (e.g. ``\MongoDB\BSON\UTCDateTime`` instead of ``\DateTime``).

.. note::

    The vector types require the MongoDB PHP extension version 2.2.0 or higher.

.. note::

    Object values are compared by reference. Replacing a mutable object with
    another instance triggers an update, even when both instances map to the
    same database value. Immutable values such as ``DateTimeImmutable`` and
    the BSON value objects are the exception: they are compared by their
    database representation, so replacing one with an equal instance does not
    trigger an update.

.. _reference-php-mapping-types:

PHP Types Mapping
_________________

.. note::
    Doctrine will skip type autoconfiguration if settings are provided explicitly.

Since version 2.4 Doctrine can determine usable defaults from property types
on document classes. Doctrine will map PHP types to ``type`` arguments as
follows:

- ``DateTime``: ``date``
- ``DateTimeImmutable``: ``date_immutable``
- ``array``: ``hash``
- ``bool``: ``bool``
- ``float``: ``float``
- ``int``: ``int``
- ``string``: ``string``
- ``Symfony\Component\Uid\Uuid``: ``uuid``

Doctrine can also autoconfigure any backed ``enum`` it encounters: ``type``
will be set to ``string`` or ``int``, depending on the enum's backing type,
and ``enumType`` to the enum's |FQCN|.

.. note::
    Nullable type does not imply ``nullable`` mapping option. You need to manually
    set ``nullable=true`` to have ``null`` values saved to the database.

Additionally Doctrine can determine ``collectionClass`` for ``ReferenceMany`` and
``EmbedMany`` collections from property's type.

Property Mapping
----------------

After a class has been marked as a document it can specify
mappings for its instance fields. Here we will only look at simple
fields that hold scalar values like strings, numbers, etc.
References to other objects and embedded objects are covered in the
chapter "Reference Mapping".

.. _basic_mapping_identifiers:

Identifiers
~~~~~~~~~~~

Every document class needs an identifier. You designate the field
that serves as the identifier with the ``#[Id]`` marker attribute.
Here is an example:

.. configuration-block::

    .. code-block:: php

        <?php

        namespace Documents;

        use Doctrine\ODM\MongoDB\Mapping\Attribute as ODM;

        #[ODM\Document]
        class User
        {
            #[ODM\Id]
            public string $id;
        }

    .. code-block:: xml

        <?xml version="1.0" encoding="UTF-8"?>
        <doctrine-mongo-mapping xmlns="http://doctrine-project.org/schemas/odm/doctrine-mongo-mapping"
                        xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
                        xsi:schemaLocation="http://doctrine-project.org/schemas/odm/doctrine-mongo-mapping
                        http://doctrine-project.org/schemas/odm/doctrine-mongo-mapping.xsd">
          <document name="Documents\User">
            <id />
          </document>
        </doctrine-mongo-mapping>

You can configure custom ID strategies if you don't want to use the default
object ID. The available strategies are:

- ``AUTO`` - Automatically generates an ObjectId or Symfony UUID depending on the identifier type.
- ``ALNUM`` - Generates an alpha-numeric string (based on an incrementing value).
- ``CUSTOM`` - Defers generation to an implementation of ``IdGenerator`` specified in the ``class`` option.
- ``INCREMENT`` - Uses another collection to auto increment an integer identifier.
- ``UUID`` - Generates a UUID identifier (deprecated).
- ``NONE`` - Do not generate any identifier. ID must be manually set.

When using the ``AUTO`` strategy in combination with a UUID identifier, the generator can create UUIDs of type 1, type 4,
and type 7 automatically. For all other UUID types, assign the identifier manually in combination with the ``NONE``
strategy.

.. note::

    The ``UUID`` generator is deprecated, as it stores UUIDs as strings. It is recommended to use the ``AUTO`` strategy
    with a ``uuid`` type identifier field instead. If you need to keep generating string UUIDs, you can use the
    ``CUSTOM`` strategy with your own generator.

Here is an example how to manually set a string identifier for your documents:

.. configuration-block::

    .. code-block:: php

        <?php

        namespace Documents;

        use Doctrine\ODM\MongoDB\Mapping\Attribute as ODM;

        #[ODM\Document]
        class MyPersistentClass
        {
            #[ODM\Id(strategy: 'NONE', type: 'string')]
            public string $id;

            //...
        }

    .. code-block:: xml

        <doctrine-mongo-mapping xmlns="http://doctrine-project.org/schemas/odm/doctrine-mongo-mapping"
                                xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
                                xsi:schemaLocation="http://doctrine-project.org/schemas/odm/doctrine-mongo-mapping
                                                    http://doctrine-project.org/schemas/odm/doctrine-mongo-mapping.xsd">

            <document name="MyPersistentClass">
                <id strategy="NONE" type="string" />
            </document>
        </doctrine-mongo-mapping>

When using the ``NONE`` strategy you will have to explicitly set an id before persisting the document:

.. code-block:: php

    <?php

    //...

    $document = new MyPersistentClass();
    $document->setId('my_unique_identifier');
    $dm->persist($document);
    $dm->flush();

Now you can retrieve the document later:

.. code-block:: php

    <?php

    //...

    $document = $dm->find(MyPersistentClass::class, 'my_unique_identifier');

You can define your own ID generator by implementing the
``Doctrine\ODM\MongoDB\Id\IdGenerator`` interface:

.. code-block:: php

    <?php

    namespace Vendor\Specific;

    use Doctrine\ODM\MongoDB\DocumentManager;
    use Doctrine\ODM\MongoDB\Id\IdGenerator;

    class Generator implements IdGenerator
    {
        public function generate(DocumentManager $dm, object $document)
        {
            // Your own logic here
            return 'my_generated_id';
        }
    }

Then specify the ``class`` option for the ``CUSTOM`` strategy:

.. configuration-block::

    .. code-block:: php

        <?php

        #[Document]
        class MyPersistentClass
        {
            #[Id(strategy: 'CUSTOM', type: 'string', options: ['class' => \Vendor\Specific\Generator::class])]
            private string $id;

            public function setId(string $id): void
            {
                $this->id = $id;
            }

            //...
        }

    .. code-block:: xml

        <doctrine-mongo-mapping xmlns="http://doctrine-project.org/schemas/odm/doctrine-mongo-mapping"
                                xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
                                xsi:schemaLocation="http://doctrine-project.org/schemas/odm/doctrine-mongo-mapping
                                                    http://doctrine-project.org/schemas/odm/doctrine-mongo-mapping.xsd">

            <document name="MyPersistentClass">
                <id strategy="CUSTOM" type="string">
                    <generator-option name="class" value="Vendor\Specific\Generator" />
                </id>
            </document>
        </doctrine-mongo-mapping>

Fields
~~~~~~

To mark a property to be persisted in the document, add the ``#[Field]``
attribute. The name and the type of the field are inferred from the property
name and type.

Example:

.. configuration-block::

    .. code-block:: php

        <?php

        namespace Documents;

        use Doctrine\ODM\MongoDB\Mapping\Attribute as ODM;

        #[ODM\Document]
        class User
        {
            // ...

            #[ODM\Field]
            public string $username;
        }

    .. code-block:: xml

        <?xml version="1.0" encoding="UTF-8"?>
        <doctrine-mongo-mapping xmlns="http://doctrine-project.org/schemas/odm/doctrine-mongo-mapping"
                        xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
                        xsi:schemaLocation="http://doctrine-project.org/schemas/odm/doctrine-mongo-mapping
                        http://doctrine-project.org/schemas/odm/doctrine-mongo-mapping.xsd">
          <document name="Documents\User">
                <id />
                <field field-name="username" type="string" />
          </document>
        </doctrine-mongo-mapping>

In that example we mapped the property ``id`` to the field ``id``
using the mapping type ``id`` and the property ``name`` is mapped
to the field ``name`` with the default mapping type ``string``.
To specify a different name for the field, you can use the ``name`` argument
of the Field attribute as follows:

.. configuration-block::

    .. code-block:: php

        <?php

        class User
        {
            #[Field(name: 'db_name')]
            public string $name;
        }

    .. code-block:: xml

        <field field-name="name" name="db_name" />

Date Fields
~~~~~~~~~~~

MongoDB has a specific database type to store date and time values. You should never
use a string to store a date. To define a date field, use the property types
``DateTime`` or ``DateTimeImmutable`` so that Doctrine maps it to a BSON date.
The ``date`` and ``date_immutable`` mapping types can be used explicitly;
they are required only if the property type is ``DateTimeInterface`` or not set.

.. configuration-block::

    .. code-block:: php

        <?php

        class User
        {
            #[Field]
            public \DateTimeImmutable $immutableDateTime;

            #[Field]
            public \DateTime $mutableDateTime;

            #[Field(type: 'date_immutable')]
            public \DateTimeInterface $datetime;
        }

    .. code-block:: xml

        <field field-name="immutableDateTime" type="date_immutable" />
        <field field-name="mutableDateTime" name="date" />
        <field field-name="datetime" name="date_immutable" />


.. note::

    Prefer using ``DateTimeImmutable`` over ``DateTime`` to avoid issues with
    mutable objects. If you need to modify a date, create a new instance
    and assign it to the property.

Multiple Document Types in a Collection
---------------------------------------

You can easily store multiple types of documents in a single collection. This
requires specifying the same collection name, ``discriminatorField``, and
(optionally) ``discriminatorMap`` mapping options for each class that will share
the collection. Here is an example:

.. code-block:: php

    <?php

    #[Document(collection: 'my_documents')]
    #[DiscriminatorField('type')]
    #[DiscriminatorMap(['article' => Article::class, 'album' => Album::class])]
    class Article
    {
        // ...
    }

    #[Document(collection: 'my_documents')]
    #[DiscriminatorField('type')]
    #[DiscriminatorMap(['article' => Article::class, 'album' => Album::class])]
    class Album
    {
        // ...
    }

All instances of ``Article`` and ``Album`` will be stored in the
``my_documents`` collection. You can query for the documents of a particular
class just like you normally would and the results will automatically be limited
based on the discriminator value for that class.

If you wish to query for multiple types of documents from the collection, you
may pass an array of document class names when creating a query builder:

.. code-block:: php

    <?php

    $query = $dm->createQuery([Article::class, Album::class]);
    $documents = $query->execute();

The above will return a cursor that will allow you to iterate over all
``Article`` and ``Album`` documents in the collections.

.. |FQCN| raw:: html
  <abbr title="Fully-Qualified Class Name">FQCN</abbr>
