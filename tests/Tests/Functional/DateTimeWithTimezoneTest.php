<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB\Tests\Functional;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ODM\MongoDB\Mapping\Annotations as ODM;
use Doctrine\ODM\MongoDB\Tests\BaseTestCase;
use Doctrine\ODM\MongoDB\Types\ClosureToPHP;
use Doctrine\ODM\MongoDB\Types\Type;
use MongoDB\BSON\UTCDateTime;
use RuntimeException;

use function assert;

/**
 * Tests the example custom mapping type from the documentation, which stores
 * a date with its timezone: docs/en/reference/custom-mapping-types.rst.
 */
class DateTimeWithTimezoneTest extends BaseTestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $this->typeRegistry->register('date_with_timezone', new DateTimeWithTimezoneType());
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

    public function testConvertToDatabaseValueStoresInstantAndTimezone(): void
    {
        $dbValue = (new DateTimeWithTimezoneType())
            ->convertToDatabaseValue(new DateTimeImmutable('2012-07-11T14:55:14-04:00'));

        self::assertIsArray($dbValue);
        self::assertInstanceOf(UTCDateTime::class, $dbValue['utc']);
        self::assertSame('1342032914000', (string) $dbValue['utc']);
        self::assertSame('-04:00', $dbValue['tz']);
    }

    public function testConvertToDatabaseValueStoresNamedTimezone(): void
    {
        $dbValue = (new DateTimeWithTimezoneType())->convertToDatabaseValue(
            new DateTimeImmutable('2012-07-11 14:55:14', new DateTimeZone('Europe/Paris')),
        );

        self::assertIsArray($dbValue);
        self::assertSame('Europe/Paris', $dbValue['tz']);
    }

    public function testConvertToDatabaseValueReturnsNullForNull(): void
    {
        self::assertNull((new DateTimeWithTimezoneType())->convertToDatabaseValue(null));
    }

    public function testConvertToPHPValueReturnsNullForNull(): void
    {
        self::assertNull((new DateTimeWithTimezoneType())->convertToPHPValue(null));
    }

    public function testRoundTripPreservesInstantTimezoneAndMilliseconds(): void
    {
        $type     = new DateTimeWithTimezoneType();
        $restored = $type->convertToPHPValue($type->convertToDatabaseValue(
            new DateTimeImmutable('2021-01-01 00:00:00.123+05:30'),
        ));

        self::assertInstanceOf(DateTimeImmutable::class, $restored);
        self::assertSame('2021-01-01 00:00:00.123+05:30', $restored->format('Y-m-d H:i:s.vP'));
    }

    public function testConvertToPHPValueThrowsForUnexpectedDatabaseValue(): void
    {
        $type = new DateTimeWithTimezoneType();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Expected array with "utc" and "tz" keys');

        $type->convertToPHPValue(['utc' => new UTCDateTime(0)]);
    }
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
