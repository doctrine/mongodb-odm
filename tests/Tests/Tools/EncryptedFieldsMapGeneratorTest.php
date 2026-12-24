<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB\Tests\Tools;

use DateTimeImmutable;
use Doctrine\ODM\MongoDB\Configuration;
use Doctrine\ODM\MongoDB\DocumentManager;
use Doctrine\ODM\MongoDB\Mapping\ClassMetadata;
use Doctrine\ODM\MongoDB\Mapping\ClassMetadataFactoryInterface;
use Doctrine\ODM\MongoDB\Mapping\MappingException;
use Doctrine\ODM\MongoDB\MongoDBException;
use Doctrine\ODM\MongoDB\Tests\UnitTestCase;
use Doctrine\ODM\MongoDB\Utility\EncryptedFieldsMapGenerator;
use Doctrine\Persistence\Mapping\AbstractClassMetadataFactory;
use Doctrine\Persistence\Mapping\Driver\MappingDriver;
use Doctrine\Persistence\Mapping\ReflectionService;
use Documents\Bars\Bar;
use Documents\Encryption\Client;
use Documents\Encryption\InvalidRootEncrypt;
use Documents\Encryption\PartiallyEncryptedContact;
use Documents\Encryption\Patient;
use Documents\Encryption\PatientProfile;
use Documents\Encryption\PatientRecord;
use Documents\Encryption\PolymorphicContact;
use Documents\Encryption\RangeTypes;
use Documents\Encryption\SchemalessContact;
use Documents\Encryption\SchemalessEncryptedContact;
use MongoDB\BSON\Decimal128;
use MongoDB\BSON\Int64;
use MongoDB\BSON\UTCDateTime;

use function array_column;
use function array_keys;
use function array_map;

use const PHP_INT_MAX;

class EncryptedFieldsMapGeneratorTest extends UnitTestCase
{
    public function testGetEncryptionFieldsMapForClass(): void
    {
        $factory            = new EncryptedFieldsMapGenerator($this->dm->getMetadataFactory());
        $encryptedFieldsMap = $factory->getEncryptedFieldsForClass(Patient::class);

        $expected = [
            [
                'path' => 'patientRecord.ssn',
                'bsonType' => 'string',
                'keyId' => null,
                'queries' => ['queryType' => 'equality'],
            ],
            [
                'path' => 'patientRecord.billing',
                'bsonType' => 'object',
                'keyId' => null,
            ],
            [
                'path' => 'patientRecord.billingAmount',
                'bsonType' => 'int',
                'keyId' => null,
                'queries' => ['queryType' => 'range', 'min' => 100, 'max' => 2000, 'sparsity' => 1, 'trimFactor' => 4],
            ],
        ];

        self::assertEquals(['fields' => $expected], $encryptedFieldsMap);
    }

    public function testGetEncryptionFieldsForClassWithEmbeddedDocument(): void
    {
        $factory            = new EncryptedFieldsMapGenerator($this->dm->getMetadataFactory());
        $encryptedFieldsMap = $factory->getEncryptedFieldsForClass(Client::class);

        $expected = [
            [
                'path' => 'name',
                'bsonType' => 'string',
                'keyId' => null,
            ],
            [
                'path' => 'clientCards',
                'bsonType' => 'array',
                'keyId' => null,
            ],
        ];

        self::assertEquals(['fields' => $expected], $encryptedFieldsMap);
    }

    public function testGetEncryptionFieldsForClassWithSeveralEmbeddedDocuments(): void
    {
        $factory            = new EncryptedFieldsMapGenerator($this->dm->getMetadataFactory());
        $encryptedFieldsMap = $factory->getEncryptedFieldsForClass(PatientProfile::class);

        $expected = [
            [
                'path' => 'nationalId',
                'bsonType' => 'string',
                'keyId' => null,
            ],
            [
                'path' => 'insurance.provider',
                'bsonType' => 'string',
                'keyId' => null,
            ],
            [
                'path' => 'insurance.policyNumber',
                'bsonType' => 'string',
                'keyId' => null,
            ],
            [
                'path' => 'contact.email',
                'bsonType' => 'string',
                'keyId' => null,
            ],
            [
                'path' => 'contact.phone',
                'bsonType' => 'string',
                'keyId' => null,
            ],
            [
                'path' => 'emergencyContact.email',
                'bsonType' => 'string',
                'keyId' => null,
            ],
            [
                'path' => 'emergencyContact.phone',
                'bsonType' => 'string',
                'keyId' => null,
            ],
        ];

        self::assertEquals(['fields' => $expected], $encryptedFieldsMap);
    }

    public function testGetEncryptionFieldsForClassWithDiscriminatorMap(): void
    {
        $factory            = new EncryptedFieldsMapGenerator($this->dm->getMetadataFactory());
        $encryptedFieldsMap = $factory->getEncryptedFieldsForClass(PolymorphicContact::class);

        $expected = [
            [
                'path' => 'contact.number',
                'bsonType' => 'string',
                'keyId' => null,
            ],
            [
                'path' => 'contact.label',
                'bsonType' => 'string',
                'keyId' => null,
            ],
            [
                'path' => 'contact.address',
                'bsonType' => 'string',
                'keyId' => null,
            ],
        ];

        self::assertEquals(['fields' => $expected], $encryptedFieldsMap);
    }

    public function testGetEncryptionFieldsForClassWithoutTargetDocument(): void
    {
        // The class of an embedded document that defines neither "targetDocument" nor
        // "discriminatorMap" is only known at runtime, so its fields cannot be encrypted.
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('The class of the embedded document field "details" in class "Documents\Encryption\SchemalessContact" cannot be determined. Define either "targetDocument" or "discriminatorMap" on the field to use automatic encryption.');

        $factory = new EncryptedFieldsMapGenerator($this->dm->getMetadataFactory());
        $factory->getEncryptedFieldsForClass(SchemalessContact::class);
    }

    public function testGetEncryptionFieldsForClassWithEncryptedEmbedWithoutTargetDocument(): void
    {
        $factory            = new EncryptedFieldsMapGenerator($this->dm->getMetadataFactory());
        $encryptedFieldsMap = $factory->getEncryptedFieldsForClass(SchemalessEncryptedContact::class);

        // An embedded field that is encrypted as a whole object does not need its class to be known.
        $expected = [
            [
                'path' => 'details',
                'bsonType' => 'array',
                'keyId' => null,
            ],
        ];

        self::assertEquals(['fields' => $expected], $encryptedFieldsMap);
    }

    public function testGetEncryptionFieldsForClassWithPartiallyEncryptedDiscriminatorMap(): void
    {
        // Encrypting the field as a whole object would also encrypt the classes that are not
        // marked with Encrypt, so the configuration is rejected as ambiguous.
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('The embedded document field "contact" in class "Documents\Encryption\PartiallyEncryptedContact" has a discriminator map where only some classes are encrypted. Encrypt all the classes of the discriminator map, or none of them.');

        $factory = new EncryptedFieldsMapGenerator($this->dm->getMetadataFactory());
        $factory->getEncryptedFieldsForClass(PartiallyEncryptedContact::class);
    }

    public function testGetEncryptionFieldsMapWithSeveralEmbeddedDocuments(): void
    {
        $classMetadataFactory = $this->createMetadataFactory(
            $this->dm->getMetadataFactory(),
            PatientProfile::class,
        );

        $factory            = new EncryptedFieldsMapGenerator($classMetadataFactory);
        $encryptedFieldsMap = $factory->getEncryptedFieldsMap();

        self::assertSame([PatientProfile::class], array_keys($encryptedFieldsMap));
        self::assertSame(
            [
                'nationalId',
                'insurance.provider',
                'insurance.policyNumber',
                'contact.email',
                'contact.phone',
                'emergencyContact.email',
                'emergencyContact.phone',
            ],
            array_column($encryptedFieldsMap[PatientProfile::class]['fields'], 'path'),
        );
    }

    public function testVariousRangeTypes(): void
    {
        $factory            = new EncryptedFieldsMapGenerator($this->dm->getMetadataFactory());
        $encryptedFieldsMap = $factory->getEncryptedFieldsForClass(RangeTypes::class);

        $expected = [
            [
                'path' => 'intField',
                'bsonType' => 'int',
                'keyId' => null,
                'queries' => ['queryType' => 'range', 'min' => 5, 'max' => 10],
            ],
            [
                'path' => 'int64Field',
                'bsonType' => 'long',
                'keyId' => null,
                'queries' => [
                    'queryType' => 'range',
                    'min' => new Int64(5),
                    'max' => new Int64(PHP_INT_MAX - 5),
                ],
            ],
            [
                'path' => 'floatField',
                'bsonType' => 'double',
                'keyId' => null,
                'queries' => ['queryType' => 'range', 'min' => 5.5, 'max' => 10.5, 'precision' => 1],
            ],
            [
                'path' => 'decimalField',
                'bsonType' => 'decimal',
                'keyId' => null,
                'queries' => ['queryType' => 'range', 'min' => new Decimal128('0.1'), 'max' => new Decimal128('0.2'), 'precision' => 2],
            ],
            [
                'path' => 'dateField',
                'bsonType' => 'date',
                'keyId' => null,
                'queries' => [
                    'queryType' => 'range',
                    'min' => new UTCDateTime(new DateTimeImmutable('2000-01-01 00:00:00')),
                    'max' => new UTCDateTime(new DateTimeImmutable('2100-01-01 00:00:00')),
                    'sparsity' => 1,
                    'trimFactor' => 3,
                    'contention' => 4,
                ],
            ],
        ];

        self::assertEquals(['fields' => $expected], $encryptedFieldsMap);
    }

    public function testRootDocumentsCannotBeEncrypted(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('The root document class "Documents\Encryption\InvalidRootEncrypt" cannot be encrypted. Only fields and embedded documents can be encrypted.');

        $factory = new EncryptedFieldsMapGenerator($this->dm->getMetadataFactory());
        $factory->getEncryptedFieldsForClass(InvalidRootEncrypt::class);
    }

    public function testGetEncryptionFieldsMap(): void
    {
        $classMetadataFactory = $this->createMetadataFactory(
            $this->dm->getMetadataFactory(),
            Patient::class,
            PatientRecord::class,
        );

        $factory            = new EncryptedFieldsMapGenerator($classMetadataFactory);
        $encryptedFieldsMap = $factory->getEncryptedFieldsMap();

        $expectedEncryptedFieldsMap = [
            Patient::class => [
                'fields' => [
                    [
                        'path' => 'patientRecord.ssn',
                        'bsonType' => 'string',
                        'keyId' => null,
                        'queries' => ['queryType' => 'equality'],
                    ],
                    [
                        'path' => 'patientRecord.billing',
                        'bsonType' => 'object',
                        'keyId' => null,
                    ],
                    [
                        'path' => 'patientRecord.billingAmount',
                        'bsonType' => 'int',
                        'keyId' => null,
                        'queries' => ['queryType' => 'range', 'min' => 100, 'max' => 2000, 'sparsity' => 1, 'trimFactor' => 4],
                    ],
                ],
            ],
        ];

        $this->assertEquals($expectedEncryptedFieldsMap, $encryptedFieldsMap);
    }

    public function testNoEncryptedFields(): void
    {
        $classMetadataFactory = $this->createMetadataFactory(
            $this->dm->getMetadataFactory(),
            Bar::class,
        );

        $factory = new EncryptedFieldsMapGenerator($classMetadataFactory);

        self::assertSame([], $factory->getEncryptedFieldsMap());
        self::assertNull($factory->getEncryptedFieldsForClass(Bar::class));
    }

    public function testNotADocumentClass(): void
    {
        $classMetadataFactory = $this->createMetadataFactory(
            $this->dm->getMetadataFactory(),
            PatientRecord::class,
        );

        $this->expectException(MongoDBException::class);
        $this->expectExceptionMessage('The class "Documents\Encryption\PatientRecord" is not a document class.');

        $factory = new EncryptedFieldsMapGenerator($classMetadataFactory);
        $factory->getEncryptedFieldsForClass(PatientRecord::class);
    }

    private function createMetadataFactory(ClassMetadataFactoryInterface $classMetadataFactory, string ...$className): ClassMetadataFactoryInterface
    {
        return new class ($classMetadataFactory, $className) extends AbstractClassMetadataFactory implements ClassMetadataFactoryInterface
        {
            /** @param array<string> $classNames */
            public function __construct(private ClassMetadataFactoryInterface $classMetadataFactory, private array $classNames)
            {
            }

            /** @return list<\Doctrine\Persistence\Mapping\ClassMetadata<object>> */
            public function getAllMetadata(): array
            {
                return array_map(
                    $this->classMetadataFactory->getMetadataFor(...),
                    $this->classNames,
                );
            }

            public function getMetadataFor(string $className): ClassMetadata
            {
                return $this->classMetadataFactory->getMetadataFor($className);
            }

            protected function initialize(): void
            {
            }

            protected function getDriver(): MappingDriver
            {
                return $this->classMetadataFactory->getDriver();
            }

            /** @param \Doctrine\Persistence\Mapping\ClassMetadata<object> $class */
            protected function wakeupReflection(\Doctrine\Persistence\Mapping\ClassMetadata $class, ReflectionService $reflService): void
            {
                $this->classMetadataFactory->wakeupReflection($class, $reflService);
            }

            /** @param \Doctrine\Persistence\Mapping\ClassMetadata<object> $class */
            protected function initializeReflection(\Doctrine\Persistence\Mapping\ClassMetadata $class, ReflectionService $reflService): void
            {
                $this->classMetadataFactory->initializeReflection($class, $reflService);
            }

            /** @param \Doctrine\Persistence\Mapping\ClassMetadata<object> $class */
            protected function isEntity(\Doctrine\Persistence\Mapping\ClassMetadata $class): bool
            {
                return $this->classMetadataFactory->isEntity($class);
            }

            /**
             * @param \Doctrine\Persistence\Mapping\ClassMetadata<object>      $class
             * @param \Doctrine\Persistence\Mapping\ClassMetadata<object>|null $parent
             */
            protected function doLoadMetadata(\Doctrine\Persistence\Mapping\ClassMetadata $class, ?\Doctrine\Persistence\Mapping\ClassMetadata $parent, bool $rootEntityFound, array $nonSuperclassParents): void
            {
                $this->classMetadataFactory->doLoadMetadata($class, $parent, $rootEntityFound, $nonSuperclassParents);
            }

            protected function newClassMetadataInstance(string $className): ClassMetadata
            {
                return $this->classMetadataFactory->newClassMetadataInstance($className);
            }

            public function setConfiguration(Configuration $config): void
            {
            }

            public function setDocumentManager(DocumentManager $dm): void
            {
            }
        };
    }
}
