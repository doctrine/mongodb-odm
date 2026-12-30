<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB\Persisters\Write;

use MongoDB\Driver\Exception\BulkWriteException;
use Throwable;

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
}
