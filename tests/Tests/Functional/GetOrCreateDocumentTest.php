<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB\Tests\Functional;

use Doctrine\ODM\MongoDB\Tests\BaseTestCase;
use Doctrine\ODM\MongoDB\Tests\CaptureDeprecationMessages;
use Documents\ForumUser;
use MongoDB\BSON\ObjectId;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;

class GetOrCreateDocumentTest extends BaseTestCase
{
    use CaptureDeprecationMessages;

    public function testCreatesAManagedDocumentFromDatabaseData(): void
    {
        $data = ['_id' => new ObjectId(), 'username' => 'alcaeus'];
        $user = $this->dm->getOrCreateDocument(ForumUser::class, $data);

        self::assertSame('alcaeus', $user->username);
        self::assertTrue($this->dm->contains($user));

        $data['username'] = 'jmikola';

        self::assertSame($user, $this->dm->getOrCreateDocument(ForumUser::class, $data));
        self::assertSame('alcaeus', $user->username);
    }

    #[IgnoreDeprecations]
    public function testUnitOfWorkMethodIsDeprecated(): void
    {
        $this->captureDeprecationMessages(
            fn () => $this->uow->getOrCreateDocument(ForumUser::class, ['_id' => new ObjectId()]),
            $errors,
        );

        self::assertSame(
            ['Since doctrine/mongodb-odm 2.19: "Doctrine\ODM\MongoDB\UnitOfWork::getOrCreateDocument()" is deprecated, use "Doctrine\ODM\MongoDB\DocumentManager::getOrCreateDocument()" instead.'],
            $errors,
        );
    }
}
