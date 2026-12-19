<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB\Tests\Functional;

use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ODM\MongoDB\Mapping\Annotations as ODM;
use Doctrine\ODM\MongoDB\Tests\BaseTestCase;
use Doctrine\ODM\MongoDB\Types\ClosureToPHP;
use Doctrine\ODM\MongoDB\Types\Type;
use Documents\User;
use InvalidArgumentException;
use MongoDB\BSON\UTCDateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function assert;
use function time;

use const PHP_INT_SIZE;

class DateTest extends BaseTestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $this->typeRegistry->register('date_with_timezone', new DateTimeWithTimezoneType());
    }

    public function testDates(): void
    {
        $user = new User();
        $user->setUsername('w00ting');
        $this->dm->persist($user);
        $this->dm->flush();

        self::assertInstanceOf(DateTime::class, $user->getCreatedAt());

        $user->setCreatedAt('1985-09-01 00:00:00');
        $this->dm->flush();
        $this->dm->clear();

        $user = $this->dm->getRepository(User::class)->findOneBy(['username' => 'w00ting']);
        self::assertNotNull($user);
        self::assertEquals('w00ting', $user->getUsername());
        self::assertInstanceOf(DateTime::class, $user->getCreatedAt());
        self::assertEquals('09/01/1985', $user->getCreatedAt()->format('m/d/Y'));
    }

    /**
     * @param DateTimeImmutable|UTCDateTime $oldValue
     * @param DateTimeImmutable|UTCDateTime $newValue
     */
    #[DataProvider('provideEquivalentDates')]
    public function testImmutableDateInstanceChangeDoesNotCauseUpdateIfValueIsTheSame($oldValue, $newValue): void
    {
        $document            = new DateImmutableDocument();
        $document->createdAt = $oldValue;
        $this->dm->persist($document);
        $this->dm->flush();
        $this->dm->clear();

        $document            = $this->dm->getRepository($document::class)->findOneBy([]);
        $document->createdAt = $newValue;
        $this->dm->getUnitOfWork()->computeChangeSets();
        $changeset = $this->dm->getUnitOfWork()->getDocumentChangeSet($document);
        self::assertEmpty($changeset);
    }

    public static function provideEquivalentDates(): array
    {
        return [
            [new DateTimeImmutable('1985-09-01 00:00:00'), new DateTimeImmutable('1985-09-01 00:00:00')],
            // The same instant in different timezones compares equal.
            [new DateTimeImmutable('2012-07-11T14:55:14-04:00'), new DateTimeImmutable('2012-07-11T19:55:14+01:00')],
            [new UTCDateTime(1342033881000), new UTCDateTime(1342033881000)],
            [DateTimeImmutable::createFromFormat('U.u', '100000000.123'), new UTCDateTime(100000000123)],
            [DateTimeImmutable::createFromFormat('U.u', '100000000.123000'), new UTCDateTime(100000000123)],
            [new UTCDateTime(100000000123), DateTimeImmutable::createFromFormat('U.u', '100000000.123')],
        ];
    }

    public function testLoadingDocumentDoesNotCauseUpdate(): void
    {
        // The hydrator assigns a clone of the date to the document and keeps
        // the original value as the snapshot. Loading a document must not
        // mark the date as changed.
        $user = new User();
        $user->setCreatedAt(new DateTime('1985-09-01 00:00:00'));
        $this->dm->persist($user);
        $this->dm->flush();
        $this->dm->clear();

        $user = $this->dm->getRepository($user::class)->findOneBy([]);
        $this->dm->getUnitOfWork()->computeChangeSets();

        self::assertEmpty($this->dm->getUnitOfWork()->getDocumentChangeSet($user));
        self::assertNotSame(
            $user->getCreatedAt(),
            $this->dm->getDocumentRegistry()->getOriginalDocumentData($user)['createdAt'],
        );
    }

    public function testTimezoneOnlyChangeCausesUpdate(): void
    {
        // The type stores the timezone of the value: replacing a date with
        // the same instant in a different timezone is a change.
        $document            = new DocumentWithTimezonedDate();
        $document->createdAt = new DateTimeImmutable('2012-07-11T14:55:14-04:00');
        $this->dm->persist($document);
        $this->dm->flush();
        $this->dm->clear();

        $document            = $this->dm->getRepository($document::class)->findOneBy([]);
        $document->createdAt = new DateTimeImmutable('2012-07-11T19:55:14+01:00');
        $this->dm->getUnitOfWork()->computeChangeSets();

        self::assertNotEmpty($this->dm->getUnitOfWork()->getDocumentChangeSet($document));
    }

    public function testReplacingMutableDateWithEqualInstanceDoesNotCauseUpdate(): void
    {
        // Date fields are compared through their database representation, as
        // in 2.17: replacing the date with an equal instance is not a change.
        $user = new User();
        $user->setCreatedAt(new DateTime('1985-09-01 00:00:00'));
        $this->dm->persist($user);
        $this->dm->flush();
        $this->dm->clear();

        $user = $this->dm->getRepository($user::class)->findOneBy([]);
        $user->setCreatedAt(new DateTime('1985-09-01 00:00:00'));

        $this->dm->getUnitOfWork()->computeChangeSets();

        self::assertEmpty($this->dm->getUnitOfWork()->getDocumentChangeSet($user));
    }

    public function testMutatedDateReplacedByCloneIsPersistedAfterPersist(): void
    {
        // The document was persisted in the same unit of work: the snapshot
        // shares the instance with the document. The modification made in
        // place before replacing the value must still be persisted.
        $user = new User();
        $user->setCreatedAt(new DateTime('2020-01-01 10:00:00'));
        $this->dm->persist($user);
        $this->dm->flush();

        $date = $user->getCreatedAt();
        self::assertInstanceOf(DateTime::class, $date);
        $date->setDate(2021, 1, 1);
        $user->setCreatedAt(clone $date);

        $this->dm->flush();
        $this->dm->clear();

        $user = $this->dm->find($user::class, $user->getId());
        self::assertInstanceOf(User::class, $user);
        self::assertSame('2021-01-01', $user->getCreatedAt()->format('Y-m-d'));
    }

    public function testReplacingImmutableOriginalInDateFieldDoesNotCauseUpdate(): void
    {
        // The original value is immutable, so it still reflects the database:
        // replacing it with an equal instance is not a change. This only holds
        // without reloading: a hydrated date field holds a DateTime.
        $user = new User();
        $user->setCreatedAt(new DateTimeImmutable('2020-01-01 10:00:00'));
        $this->dm->persist($user);
        $this->dm->flush();

        $user->setCreatedAt(new DateTimeImmutable('2020-01-01 10:00:00'));

        $this->dm->getUnitOfWork()->computeChangeSets();

        self::assertEmpty($this->dm->getUnitOfWork()->getDocumentChangeSet($user));
    }

    public function testMutatedDateReplacedByCloneIsChanged(): void
    {
        $user = new User();
        $user->setCreatedAt(new DateTime('2020-01-01 10:00:00'));
        $this->dm->persist($user);
        $this->dm->flush();
        $this->dm->clear();

        $user = $this->dm->getRepository($user::class)->findOneBy([]);

        // The date of the document is modified in place, then replaced by a
        // clone. The database representation is the same on both sides, but
        // the value in the database is the one before the modification. The
        // change must not be skipped.
        $date = $user->getCreatedAt();
        self::assertInstanceOf(DateTime::class, $date);
        $date->setDate(2021, 1, 1);
        $user->setCreatedAt(clone $date);

        $this->dm->getUnitOfWork()->computeChangeSets();

        self::assertNotEmpty($this->dm->getUnitOfWork()->getDocumentChangeSet($user));
    }

    public function testDateInstanceChangeWhenValueDifferenceIsSubSecond(): void
    {
        $user = new User();
        $user->setCreatedAt(new UTCDateTime(100000000000));
        $this->dm->persist($user);
        $this->dm->flush();
        $this->dm->clear();

        $user = $this->dm->getRepository($user::class)->findOneBy([]);
        $user->setCreatedAt(new UTCDateTime(100000000123));
        $this->dm->getUnitOfWork()->computeChangeSets();
        $changeset = $this->dm->getUnitOfWork()->getDocumentChangeSet($user);
        self::assertNotEmpty($changeset);
    }

    public function testNullableDateInstanceValue(): void
    {
        $user = new User();
        $user->setCreatedAt(new DateTime('1985-09-01'));
        $this->dm->persist($user);
        $this->dm->flush();
        $this->dm->clear();

        $user = $this->dm->getRepository($user::class)->findOneBy([]);
        self::assertInstanceOf(DateTime::class, $user->getCreatedAt());
        self::assertNull($user->getDisabledAt());
    }

    public function testDateInstanceValueChangeDoesCauseUpdateIfValueIsTheSame(): void
    {
        // The hydrator assigns a clone of the date to the document and the
        // snapshot keeps its own copy. A modification made in place is
        // therefore visible through the property only, and the old value of
        // the change set is pristine.
        $user = new User();
        $user->setCreatedAt(new DateTime('1985-09-01'));
        $this->dm->persist($user);
        $this->dm->flush();
        $this->dm->clear();

        $user      = $this->dm->getRepository($user::class)->findOneBy([]);
        $createdAt = $user->getCreatedAt();
        self::assertInstanceOf(DateTime::class, $createdAt);
        $createdAt->setTimestamp(time() - 3600);

        $this->dm->getUnitOfWork()->computeChangeSets();
        $changeset = $this->dm->getUnitOfWork()->getDocumentChangeSet($user);
        self::assertNotEmpty($changeset);
        self::assertNotEquals($changeset['createdAt'][0], $changeset['createdAt'][1]);
    }

    public function testOldDate(): void
    {
        if (PHP_INT_SIZE === 4) {
            $this->expectException(InvalidArgumentException::class);
        }

        $user = new User();
        $user->setUsername('datetest');
        $user->setCreatedAt('1900-01-01');
        $this->dm->persist($user);
        $this->dm->flush();

        $user->setUsername('datetest2');
        $this->dm->flush();

        $this->dm->clear();

        $test = $this->dm->getDocumentCollection(User::class)->findOne(['username' => 'datetest2']);
        self::assertArrayHasKey('createdAt', $test);

        $user = $this->dm->getRepository(User::class)->findOneBy(['username' => 'datetest2']);
        self::assertInstanceOf(DateTime::class, $user->getCreatedAt());
        self::assertEquals('1900-01-01', $user->getCreatedAt()->format('Y-m-d'));
    }
}

#[ODM\Document]
class DateImmutableDocument
{
    #[ODM\Id]
    public ?string $id = null;

    /** @var DateTimeImmutable|UTCDateTime|null */
    #[ODM\Field(type: 'date_immutable')]
    public $createdAt = null;
}

#[ODM\Document]
class DocumentWithTimezonedDate
{
    #[ODM\Id]
    public ?string $id = null;

    #[ODM\Field(type: 'date_with_timezone')]
    public ?DateTimeImmutable $createdAt = null;
}

class DateTimeWithTimezoneType extends Type
{
    use ClosureToPHP;

    /** @param array{utc: UTCDateTime, tz: string}|null $value */
    public function convertToPHPValue($value): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }

        if (! isset($value['utc'], $value['tz'])) {
            throw new RuntimeException('Database value cannot be converted to date with timezone. Expected array with "utc" and "tz" keys.');
        }

        return DateTimeImmutable::createFromMutable(
            $value['utc']->toDateTime()->setTimeZone(new DateTimeZone($value['tz'])),
        );
    }

    /** @return array{utc: UTCDateTime, tz: string}|null */
    public function convertToDatabaseValue($value): ?array
    {
        if ($value === null) {
            return null;
        }

        assert($value instanceof DateTimeImmutable);

        return ['utc' => new UTCDateTime($value), 'tz' => $value->getTimezone()->getName()];
    }
}
