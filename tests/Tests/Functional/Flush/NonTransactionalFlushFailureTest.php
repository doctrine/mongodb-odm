<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB\Tests\Functional\Flush;

use Documents\ForumUser;
use Documents\User;

class NonTransactionalFlushFailureTest extends FlushFailureTestCase
{
    protected static bool $allowsTransactions = false;

    public function testPartiallyFailedInsertIsNotRecoverable(): void
    {
        $this->dm->getDocumentCollection(ForumUser::class)->createIndex(['username' => 1], ['unique' => true]);

        $duplicate = $this->createForumUser('alcaeus');
        $this->dm->persist($this->createForumUser('alcaeus'));
        $this->dm->persist($duplicate);
        $this->dm->persist($this->createForumUser('jmikola'));

        $this->assertFlushFails();

        // Inserts are ordered: the first was written, the remaining ones were not
        self::assertSame(1, $this->countDocuments(ForumUser::class));

        $duplicate->username = 'GromNaN';

        // Wrong behaviour: the document that was written is inserted again
        $exception = $this->assertFlushFails();
        self::assertStringContainsString('_id_', $exception->getMessage());
        self::assertSame(1, $this->countDocuments(ForumUser::class));
    }

    public function testPartiallyFailedInsertWithEmbeddedDocumentIsNotRecoverable(): void
    {
        $this->dm->getDocumentCollection(User::class)->createIndex(['username' => 1], ['unique' => true]);

        $users = [];
        foreach ([0, 1] as $key) {
            $users[$key] = new User();
            $users[$key]->setUsername('alcaeus');
            $users[$key]->setAddress($this->createAddress('Olching'));
            $this->dm->persist($users[$key]);
        }

        $this->assertFlushFails();

        self::assertSame(1, $this->countDocuments(User::class, ['address.city' => 'Olching']));

        $users[1]->setUsername('jmikola');

        // Wrong behaviour: the document that was written is inserted again
        $exception = $this->assertFlushFails();
        self::assertStringContainsString('_id_', $exception->getMessage());
        self::assertSame(1, $this->countDocuments(User::class));
    }
}
