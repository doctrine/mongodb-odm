<?php

declare(strict_types=1);

namespace Documentation\CustomMapping;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ODM\MongoDB\Types\ClosureToPHP;
use Doctrine\ODM\MongoDB\Types\Type;
use MongoDB\BSON\UTCDateTime;
use RuntimeException;

use function gettype;
use function is_array;
use function sprintf;

class DateTimeWithTimezoneType extends Type
{
    // This trait provides default closureToPHP used during data hydration
    use ClosureToPHP;

    /** @param array{utc: UTCDateTime, tz: string}|DateTimeImmutable $value */
    public function convertToPHPValue($value): DateTimeImmutable
    {
        if ($value instanceof DateTimeImmutable) {
            return $value;
        }

        if (! isset($value['utc'], $value['tz'])) {
            throw new RuntimeException('Database value cannot be converted to date with timezone. Expected array with "utc" and "tz" keys.');
        }

        $timeZone = new DateTimeZone($value['tz']);
        $dateTime = $value['utc']
            ->toDateTime()
            ->setTimeZone($timeZone);

        return DateTimeImmutable::createFromMutable($dateTime);
    }

    /** @return array{utc: UTCDateTime, tz: string} */
    public function convertToDatabaseValue($value): array
    {
        if (is_array($value) && isset($value['utc'], $value['tz'])) {
            return $value;
        }

        if (! $value instanceof DateTimeImmutable) {
            throw new RuntimeException(
                sprintf(
                    'Expected instance of \DateTimeImmutable, got %s',
                    gettype($value),
                ),
            );
        }

        return [
            'utc' => new UTCDateTime($value),
            'tz' => $value->getTimezone()->getName(),
        ];
    }
}
