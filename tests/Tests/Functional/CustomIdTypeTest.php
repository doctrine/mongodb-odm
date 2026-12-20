<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB\Tests\Functional;

use Doctrine\ODM\MongoDB\DocumentManager;
use Doctrine\ODM\MongoDB\Id\IdGenerator;
use Doctrine\ODM\MongoDB\Mapping\Attribute as ODM;
use Doctrine\ODM\MongoDB\Tests\BaseTestCase;
use Doctrine\ODM\MongoDB\Types\Type;
use InvalidArgumentException;

use function assert;
use function is_string;

/**
 * Custom identifier types must receive the database representation in
 * convertToPHPValue(), including for generated identifiers and references
 * (see https://github.com/doctrine/mongodb-odm/issues/2101).
 */
class CustomIdTypeTest extends BaseTestCase
{
    private const ID = '507f1f77bcf86cd799439011';

    public function setUp(): void
    {
        parent::setUp();

        $this->typeRegistry->register('strict_custom_id', new StrictCustomIdType());
    }

    public function testPersistWithExplicitCustomId(): void
    {
        $document     = new CustomIdDocument();
        $document->id = new CustomIdentifier(self::ID);

        $this->dm->persist($document);
        $this->dm->flush();

        $raw = $this->dm->getDocumentCollection(CustomIdDocument::class)->findOne([]);
        assert($raw !== null);
        self::assertSame(self::ID, $raw['_id']);
        self::assertEquals(new CustomIdentifier(self::ID), $document->id);
    }

    public function testFindRoundTrip(): void
    {
        $document     = new CustomIdDocument();
        $document->id = new CustomIdentifier(self::ID);

        $this->dm->persist($document);
        $this->dm->flush();
        $this->dm->clear();

        $found = $this->dm->find(CustomIdDocument::class, new CustomIdentifier(self::ID));

        self::assertNotNull($found);
        self::assertEquals(new CustomIdentifier(self::ID), $found->id);
    }

    public function testGetReferenceWithCustomId(): void
    {
        $document     = new CustomIdDocument();
        $document->id = new CustomIdentifier(self::ID);

        $this->dm->persist($document);
        $this->dm->flush();
        $this->dm->clear();

        $id        = new CustomIdentifier(self::ID);
        $reference = $this->dm->getReference(CustomIdDocument::class, $id);

        self::assertTrue(self::isLazyObject($reference));
        self::assertEquals($id, $reference->id);
    }

    public function testGetPartialReferenceWithCustomId(): void
    {
        $document     = new CustomIdDocument();
        $document->id = new CustomIdentifier(self::ID);

        $this->dm->persist($document);
        $this->dm->flush();
        $this->dm->clear();

        $id      = new CustomIdentifier(self::ID);
        $partial = $this->dm->getPartialReference(CustomIdDocument::class, $id);

        self::assertEquals($id, $partial->id);
        self::assertSame($partial, $this->dm->getReference(CustomIdDocument::class, $id));
    }

    public function testPersistWithGeneratedCustomId(): void
    {
        $document = new GeneratedCustomIdDocument();

        $this->dm->persist($document);
        $this->dm->flush();

        self::assertEquals(new CustomIdentifier('generated-id'), $document->id);

        $raw = $this->dm->getDocumentCollection(GeneratedCustomIdDocument::class)->findOne([]);
        assert($raw !== null);
        self::assertSame('generated-id', $raw['_id']);

        $this->dm->clear();

        $found = $this->dm->find(GeneratedCustomIdDocument::class, $document->id);
        self::assertNotNull($found);
        self::assertEquals(new CustomIdentifier('generated-id'), $found->id);
    }
}

final class CustomIdentifier
{
    public function __construct(public readonly string $value)
    {
    }
}

/**
 * A type that rejects PHP values in convertToPHPValue() and database values
 * in convertToDatabaseValue(), except for string generator output.
 */
class StrictCustomIdType extends Type
{
    public function convertToDatabaseValue(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof CustomIdentifier) {
            return $value->value;
        }

        // Generators may output the database representation directly
        if (is_string($value)) {
            return $value;
        }

        throw new InvalidArgumentException('Unexpected database value of type ' . $value::class);
    }

    public function convertToPHPValue(mixed $value): ?CustomIdentifier
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            return new CustomIdentifier($value);
        }

        throw new InvalidArgumentException('Unexpected PHP value of type ' . $value::class);
    }
}

class GeneratedId implements IdGenerator
{
    public function generate(DocumentManager $dm, object $document): mixed
    {
        return 'generated-id';
    }
}

#[ODM\Document(collection: 'custom_id_type_strict')]
class CustomIdDocument
{
    #[ODM\Id(type: 'strict_custom_id', strategy: 'none')]
    public ?CustomIdentifier $id = null;
}

#[ODM\Document(collection: 'custom_id_type_strict_generated')]
class GeneratedCustomIdDocument
{
    #[ODM\Id(type: 'strict_custom_id', strategy: 'custom', options: ['class' => GeneratedId::class])]
    public ?CustomIdentifier $id = null;
}
