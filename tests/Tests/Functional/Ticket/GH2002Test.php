<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB\Tests\Functional\Ticket;

use Doctrine\ODM\MongoDB\Mapping\Annotations as ODM;
use Doctrine\ODM\MongoDB\Mapping\MappingException;
use Doctrine\ODM\MongoDB\Tests\BaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function sprintf;

class GH2002Test extends BaseTestCase
{
    /** @param array<string, mixed> $expectedReference */
    #[DataProvider('getValidReferenceData')]
    public function testBuildingReferenceCreatesCorrectStructure(array $expectedReference, object $document): void
    {
        $this->dm->persist($document);

        $metadata = $this->dm->getClassMetadata($document::class);
        $this->dm->getUnitOfWork()->computeChangeSet($metadata, $document);

        $data = $this->dm->getPersisterRegistry()->getPersistenceBuilder()->prepareInsertData($document);

        self::assertArraySubset($expectedReference, $data['parentDocument']);
    }

    public static function getValidReferenceData(): array
    {
        return [
            'discriminatedDocument' => [
                'expectedReference' => ['$ref' => 'GH2002DocumentA', 'class' => GH2002DocumentA::class],
                'document' => new GH2002DocumentB(new GH2002DocumentA()),
            ],
            'referenceWithoutTargetDocument' => [
                'expectedReference' => ['$ref' => 'GH2002DocumentA', '_doctrine_class_name' => GH2002DocumentA::class],
                'document' => new GH2002ReferenceWithoutTargetDocument(new GH2002DocumentA()),
            ],
            'referenceWithoutTargetDocumentWithDiscriminatorField' => [
                'expectedReference' => ['$ref' => 'GH2002DocumentA', 'referencedClass' => GH2002DocumentA::class],
                'document' => new GH2002ReferenceWithoutTargetDocumentWithDiscriminatorField(new GH2002DocumentA()),
            ],
            'referenceWithDiscriminatorField' => [
                'expectedReference' => ['$ref' => 'GH2002DocumentA', 'referencedClass' => GH2002DocumentA::class],
                'document' => new GH2002ReferenceWithDiscriminatorField(new GH2002DocumentA()),
            ],
            'referenceWithPartialDiscriminatorMapListedDocument' => [
                'expectedReference' => ['$ref' => 'GH2002DocumentA', 'referencedClass' => 'B'],
                'document' => new GH2002ReferenceWithPartialDiscriminatorMap(new GH2002DocumentB()),
            ],
            'documentWithDiscriminatorMapListedDocument' => [
                'expectedReference' => ['$ref' => 'GH2002DocumentWithDiscriminatorMapA', 'type' => 'A'],
                'document' => new GH2002DocumentWithDiscriminatorMapA(new GH2002DocumentWithDiscriminatorMapA()),
            ],
        ];
    }

    #[DataProvider('getInvalidReferenceData')]
    public function testBuildingReferenceForUnlistedClassCausesException(string $expectedExceptionMessage, object $document): void
    {
        $this->dm->persist($document);

        $metadata = $this->dm->getClassMetadata($document::class);
        $this->dm->getUnitOfWork()->computeChangeSet($metadata, $document);

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage($expectedExceptionMessage);
        $this->dm->getPersisterRegistry()->getPersistenceBuilder()->prepareInsertData($document);
    }

    public static function getInvalidReferenceData(): array
    {
        return [
            'referenceWithPartialDiscriminatorMapUnlistedDocument' => [
                'expectedExceptionMessage' => sprintf('Document class "%s" is unlisted in the discriminator map.', GH2002DocumentA::class),
                'document' => new GH2002ReferenceWithPartialDiscriminatorMap(new GH2002DocumentA()),
            ],
            'documentWithDiscriminatorMapUnlistedDocument' => [
                'expectedExceptionMessage' => sprintf('Document class "%s" is unlisted in the discriminator map.', GH2002DocumentWithDiscriminatorMapB::class),
                'document' => new GH2002DocumentWithDiscriminatorMapA(new GH2002DocumentWithDiscriminatorMapB()),
            ],
        ];
    }
}

#[ODM\Document]
#[ODM\InheritanceType('SINGLE_COLLECTION')]
#[ODM\DiscriminatorField('class')]
class GH2002DocumentA
{
    /** @var string */
    #[ODM\Id]
    public $id;

    /** @var GH2002DocumentA */
    #[ODM\ReferenceOne(targetDocument: self::class, cascade: 'all')]
    public $parentDocument;

    public function __construct(?GH2002DocumentA $parentDocument = null)
    {
        $this->parentDocument = $parentDocument;
    }
}

#[ODM\Document]
class GH2002DocumentB extends GH2002DocumentA
{
}

#[ODM\Document]
class GH2002ReferenceWithoutTargetDocument
{
    /** @var string */
    #[ODM\Id]
    public $id;

    /** @var GH2002DocumentA */
    #[ODM\ReferenceOne(cascade: 'all')]
    public $parentDocument;

    public function __construct(?GH2002DocumentA $parentDocument = null)
    {
        $this->parentDocument = $parentDocument;
    }
}

#[ODM\Document]
class GH2002ReferenceWithoutTargetDocumentWithDiscriminatorField
{
    /** @var string */
    #[ODM\Id]
    public $id;

    /** @var GH2002DocumentA */
    #[ODM\ReferenceOne(discriminatorField: 'referencedClass', cascade: 'all')]
    public $parentDocument;

    public function __construct(?GH2002DocumentA $parentDocument = null)
    {
        $this->parentDocument = $parentDocument;
    }
}

#[ODM\Document]
class GH2002ReferenceWithDiscriminatorField
{
    /** @var string */
    #[ODM\Id]
    public $id;

    /** @var GH2002DocumentA */
    #[ODM\ReferenceOne(targetDocument: GH2002DocumentA::class, discriminatorField: 'referencedClass', cascade: 'all')]
    public $parentDocument;

    public function __construct(?GH2002DocumentA $parentDocument = null)
    {
        $this->parentDocument = $parentDocument;
    }
}

#[ODM\Document]
class GH2002ReferenceWithPartialDiscriminatorMap
{
    /** @var string */
    #[ODM\Id]
    public $id;

    /** @var GH2002DocumentA */
    #[ODM\ReferenceOne(discriminatorField: 'referencedClass', discriminatorMap: ['B' => GH2002DocumentB::class], cascade: 'all')]
    public $parentDocument;

    public function __construct(?GH2002DocumentA $parentDocument = null)
    {
        $this->parentDocument = $parentDocument;
    }
}

#[ODM\Document]
#[ODM\InheritanceType('SINGLE_COLLECTION')]
#[ODM\DiscriminatorField('type')]
#[ODM\DiscriminatorMap(['A' => GH2002DocumentWithDiscriminatorMapA::class])]
class GH2002DocumentWithDiscriminatorMapA
{
    /** @var string */
    #[ODM\Id]
    public $id;

    /** @var GH2002DocumentWithDiscriminatorMapA */
    #[ODM\ReferenceOne(targetDocument: self::class, cascade: 'all')]
    public $parentDocument;

    public function __construct(?GH2002DocumentWithDiscriminatorMapA $parentDocument = null)
    {
        $this->parentDocument = $parentDocument;
    }
}

#[ODM\Document]
class GH2002DocumentWithDiscriminatorMapB extends GH2002DocumentWithDiscriminatorMapA
{
}
