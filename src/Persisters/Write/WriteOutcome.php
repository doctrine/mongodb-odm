<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB\Persisters\Write;

use MongoDB\Driver\Exception\BulkWriteException;
use Throwable;

use function array_diff_key;
use function array_keys;
use function preg_grep;

/** @internal */
final class WriteOutcome
{
    /**
     * Whether the server may or may not have applied the failed write: either
     * its reply never arrived, or it could not satisfy the write concern.
     * Anything else is taken as proof that the write was not applied.
     */
    public static function isUnknown(Throwable $exception): bool
    {
        if (! $exception instanceof BulkWriteException) {
            return false;
        }

        $result = $exception->getWriteResult();

        return $result->getWriteConcernError() !== null
            || (! $result->getWriteErrors() && ! $result->getErrorReplies());
    }

    /**
     * Whether applying the update a second time leaves the same data behind.
     *
     * @param array<string, mixed> $update
     */
    public static function canRepeat(array $update): bool
    {
        if (array_diff_key($update, ['$set' => true, '$unset' => true, '$setOnInsert' => true, '$addToSet' => true])) {
            return false;
        }

        // Once an array has been compacted, unsetting an index hits another element
        return ! preg_grep('/\.\d+$/', array_keys((array) ($update['$unset'] ?? [])));
    }
}
