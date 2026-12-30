<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB\Tests\Persisters\Write;

use Doctrine\ODM\MongoDB\Persisters\Write\WriteOutcome;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class WriteOutcomeTest extends TestCase
{
    /** @param array<string, mixed> $update */
    #[TestWith([['$set' => ['a' => 1, 'b.0.c' => 2]], true])]
    #[TestWith([['$unset' => ['a' => true]], true])]
    #[TestWith([['$set' => ['a' => 1], '$setOnInsert' => ['b' => 1]], true])]
    #[TestWith([['$addToSet' => ['a' => ['$each' => [1]]]], true])]
    #[TestWith([['$unset' => ['a.0' => true]], false])]
    #[TestWith([['$set' => ['a' => 1], '$inc' => ['b' => 1]], false])]
    #[TestWith([['$push' => ['a' => 1]], false])]
    #[TestWith([['$pull' => ['a' => null]], false])]
    public function testCanRepeat(array $update, bool $expected): void
    {
        self::assertSame($expected, WriteOutcome::canRepeat($update));
    }
}
