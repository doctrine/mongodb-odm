<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB\Tests;

use Closure;
use Doctrine\ODM\MongoDB\UnitOfWork;
use Documents\ForumUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;

class UnitOfWorkDeprecationsTest extends BaseTestCase
{
    use CaptureDeprecationMessages;

    /** @return iterable<string, array{string, Closure(UnitOfWork): object}> */
    public static function provideDeprecatedPersisterGetters(): iterable
    {
        yield 'document persister' => [
            'getDocumentPersister',
            static fn (UnitOfWork $uow): object => $uow->getDocumentPersister(ForumUser::class),
        ];

        yield 'collection persister' => [
            'getCollectionPersister',
            static fn (UnitOfWork $uow): object => $uow->getCollectionPersister(),
        ];
    }

    /** @param Closure(UnitOfWork): object $getPersister */
    #[DataProvider('provideDeprecatedPersisterGetters')]
    #[IgnoreDeprecations]
    public function testPersisterGettersAreDeprecated(string $method, Closure $getPersister): void
    {
        $persister = $this->captureDeprecationMessages(fn () => $getPersister($this->uow), $errors);

        self::assertSame($persister, $this->captureDeprecationMessages(fn () => $getPersister($this->uow), $errors));
        self::assertSame(
            ['Since doctrine/mongodb-odm 2.19: "Doctrine\ODM\MongoDB\UnitOfWork::' . $method . '()" is deprecated.'],
            $errors,
        );
    }
}
