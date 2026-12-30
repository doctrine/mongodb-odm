<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB;

use function array_map;
use function array_unique;
use function count;
use function implode;
use function sprintf;

/**
 * Thrown when flushing while it is unknown whether an earlier flush wrote some
 * of the managed documents. Refresh or detach those documents to continue.
 */
final class DocumentsNeedRefreshException extends MongoDBException
{
    /** @param non-empty-list<object> $documents */
    public function __construct(private readonly array $documents)
    {
        parent::__construct(sprintf(
            'Cannot flush: it is unknown whether an earlier flush wrote %d document(s) of class %s. Refresh or detach them first.',
            count($documents),
            implode(', ', array_unique(array_map(static fn (object $document) => $document::class, $documents))),
        ));
    }

    /** @return non-empty-list<object> */
    public function getDocuments(): array
    {
        return $this->documents;
    }
}
