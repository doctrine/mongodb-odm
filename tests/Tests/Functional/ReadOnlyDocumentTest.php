<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB\Tests\Functional;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ODM\MongoDB\Mapping\Annotations as ODM;
use Doctrine\ODM\MongoDB\PersistentCollection\PersistentCollectionInterface;
use Doctrine\ODM\MongoDB\Tests\BaseTestCase;
use Documents\Phonenumber;
use Documents\User;
use MongoDB\BSON\ObjectId;

class ReadOnlyDocumentTest extends BaseTestCase
{
    public function testCanBeInserted(): void
    {
        $rod = new ReadOnlyDocument('yay');
        $this->dm->persist($rod);
        $this->dm->flush();
        $this->dm->clear();

        $rod = $this->dm->find(ReadOnlyDocument::class, $rod->id);
        self::assertNotNull($rod);
        self::assertSame('yay', $rod->value);
    }

    public function testCanBeUpserted(): void
    {
        $rod     = new ReadOnlyDocument('yay');
        $rod->id = new ObjectId();
        $this->dm->persist($rod);
        $this->dm->flush();
        $this->dm->clear();

        $rod = $this->dm->find(ReadOnlyDocument::class, $rod->id);
        self::assertNotNull($rod);
        self::assertSame('yay', $rod->value);
    }

    public function testCanBeRemoved(): void
    {
        $rod = new ReadOnlyDocument('yay');
        $this->dm->persist($rod);
        $this->dm->flush();
        $this->dm->clear();

        $rod = $this->dm->find(ReadOnlyDocument::class, $rod->id);
        $this->dm->remove($rod);
        $this->dm->flush();
        $this->dm->clear();

        $rod = $this->dm->find(ReadOnlyDocument::class, $rod->id);
        self::assertNull($rod);
    }

    public function testChangingValueDoesNotProduceChangeSet(): void
    {
        $rod = new ReadOnlyDocument('yay');
        $this->dm->persist($rod);
        $this->dm->flush();
        $rod->value = 'o.O';
        $this->uow->recomputeSingleDocumentChangeSet($this->dm->getClassMetadata(ReadOnlyDocument::class), $rod);
        self::assertEmpty($this->uow->getDocumentChangeSet($rod));
    }

    public function testBorrowedCollectionIsNotClonedOntoReadOnlyDocument(): void
    {
        $rod  = new ReadOnlyDocument('yay');
        $user = new User();
        $user->addPhonenumber(new Phonenumber('12345'));
        $this->dm->persist($rod);
        $this->dm->persist($user);
        $this->dm->flush();

        $phonenumbers      = $user->getPhonenumbers();
        $rod->phonenumbers = $phonenumbers;
        $this->uow->recomputeSingleDocumentChangeSet($this->dm->getClassMetadata(ReadOnlyDocument::class), $rod);

        self::assertInstanceOf(PersistentCollectionInterface::class, $phonenumbers);
        self::assertSame($phonenumbers, $rod->phonenumbers);
        self::assertSame($user, $phonenumbers->getOwner());
    }

    public function testCantBeUpdated(): void
    {
        $rod = new ReadOnlyDocument('yay');
        $this->dm->persist($rod);
        $this->dm->flush();
        $this->dm->clear();

        $rod        = $this->dm->find(ReadOnlyDocument::class, $rod->id);
        $rod->value = 'o.O';
        $this->dm->flush();
        $this->dm->clear();

        $rod = $this->dm->find(ReadOnlyDocument::class, $rod->id);
        self::assertSame('yay', $rod->value);
    }
}

#[ODM\Document(readOnly: true)]
class ReadOnlyDocument
{
    /** @var ObjectId|null */
    #[ODM\Id]
    public $id;

    /** @var string */
    #[ODM\Field(type: 'string')]
    public $value;

    /** @var Collection<int, Phonenumber> */
    #[ODM\EmbedMany(targetDocument: Phonenumber::class)]
    public $phonenumbers;

    public function __construct(string $value)
    {
        $this->value        = $value;
        $this->phonenumbers = new ArrayCollection();
    }
}
