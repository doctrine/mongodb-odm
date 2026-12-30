<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB\Tests;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\Common\Collections\Criteria;
use Doctrine\Common\Collections\Order;
use Doctrine\Deprecations\Deprecation;
use Documents\Account;
use Documents\Address;
use Documents\Developer;
use Documents\Group;
use Documents\Phonenumber;
use Documents\SubProject;
use Documents\User;
use MongoDB\BSON\ObjectId;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use SortDirection;

use function enum_exists;

use const DOCTRINE_MONGODB_DATABASE;

class DocumentRepositoryTest extends BaseTestCase
{
    use CaptureDeprecationMessages;

    public function testMatchingAcceptsCriteriaWithNullWhereExpression(): void
    {
        $repository = $this->dm->getRepository(User::class);
        $criteria   = new Criteria();

        self::assertNull($criteria->getWhereExpression());
        self::assertInstanceOf(Collection::class, $repository->matching($criteria));
    }

    #[RunInSeparateProcess]
    public function testMatchingAppliesCriteriaOrderingsWithoutDeprecation(): void
    {
        $andy = new User();
        $andy->setUsername('Andy');
        $george = new User();
        $george->setUsername('George');
        $this->dm->persist($andy);
        $this->dm->persist($george);
        $this->dm->flush();

        $direction  = enum_exists(Order::class) ? Order::Descending : 'DESC';
        $criteria   = (new Criteria())->orderBy(['username' => $direction]);
        $repository = $this->dm->getRepository(User::class);

        Deprecation::enableWithTriggerError();
        $documents = $this->captureDeprecationMessages(static fn () => $repository->matching($criteria), $deprecations);

        self::assertSame([$george, $andy], $documents->toArray());
        self::assertSame([], $deprecations);
    }

    public function testFindByRefOneFull(): void
    {
        $user    = new User();
        $account = new Account();
        $user->setAccount($account);
        $this->dm->persist($user);
        $this->dm->persist($account);
        $this->dm->flush();

        $query         = $this->dm
            ->getUnitOfWork()
            ->getDocumentPersister(User::class)
            ->getCriteriaPreparer()
            ->prepareQueryOrNewObj(['account' => $account]);
        $expectedQuery = [
            'account.$ref' => $this->dm->getDocumentCollection(Account::class)->getCollectionName(),
            'account.$id' => new ObjectId($account->getId()),
        ];
        self::assertEquals($expectedQuery, $query);

        self::assertSame($user, $this->dm->getRepository(User::class)->findOneBy(['account' => $account]));
    }

    public function testFindByRefOneWithoutTargetDocumentFull(): void
    {
        $user    = new User();
        $account = new Account();
        $user->setAccount($account);
        $this->dm->persist($user);
        $this->dm->persist($account);
        $this->dm->flush();

        $query         = $this->dm
            ->getUnitOfWork()
            ->getDocumentPersister(Account::class)
            ->getCriteriaPreparer()
            ->prepareQueryOrNewObj(['user' => $user]);
        $expectedQuery = [
            'user.$ref' => 'users',
            'user.$id' => new ObjectId($user->getId()),
            'user.$db' => DOCTRINE_MONGODB_DATABASE,
            'user._doctrine_class_name' => User::class,
        ];
        self::assertEquals($expectedQuery, $query);

        self::assertSame($account, $this->dm->getRepository(Account::class)->findOneBy(['user' => $user]));
    }

    public function testFindByRefOneWithoutTargetDocumentStoredAsDbRef(): void
    {
        $user    = new User();
        $account = new Account();
        $account->setUserDbRef($user);
        $this->dm->persist($user);
        $this->dm->persist($account);
        $this->dm->flush();

        $query         = $this->dm
            ->getUnitOfWork()
            ->getDocumentPersister(Account::class)
            ->getCriteriaPreparer()
            ->prepareQueryOrNewObj(['userDbRef' => $user]);
        $expectedQuery = [
            'userDbRef.$ref' => 'users',
            'userDbRef.$id' => new ObjectId($user->getId()),
            'userDbRef._doctrine_class_name' => User::class,
        ];
        self::assertEquals($expectedQuery, $query);

        self::assertSame($account, $this->dm->getRepository(Account::class)->findOneBy(['userDbRef' => $user]));
    }

    public function testFindDiscriminatedByRefManyFull(): void
    {
        $project   = new SubProject('mongodb-odm');
        $developer = new Developer('alcaeus', new ArrayCollection([$project]));
        $this->dm->persist($project);
        $this->dm->persist($developer);
        $this->dm->flush();

        $query         = $this->dm
            ->getUnitOfWork()
            ->getDocumentPersister(Developer::class)
            ->getCriteriaPreparer()
            ->prepareQueryOrNewObj(['projects' => $project]);
        $expectedQuery = [
            'projects' => [
                '$elemMatch' => [
                    '$ref' => $this->dm->getDocumentCollection(SubProject::class)->getCollectionName(),
                    '$id' => new ObjectId($project->getId()),
                    'type' => 'sub-project',
                ],
            ],
        ];
        self::assertEquals($expectedQuery, $query);

        self::assertSame($developer, $this->dm->getRepository(Developer::class)->findOneBy(['projects' => $project]));
    }

    public function testFindByRefOneSimple(): void
    {
        $user    = new User();
        $account = new Account();
        $user->setAccountSimple($account);
        $this->dm->persist($user);
        $this->dm->persist($account);
        $this->dm->flush();
        self::assertSame($user, $this->dm->getRepository(User::class)->findOneBy(['accountSimple' => $account]));
    }

    public function testFindByEmbedOne(): void
    {
        $user    = new User();
        $address = new Address();
        $address->setCity('Cracow');
        $user->setAddress($address);
        $this->dm->persist($user);
        $this->dm->flush();
        self::assertSame($user, $this->dm->getRepository(User::class)->findOneBy(['address' => $address]));
    }

    public function testFindByRefManyFull(): void
    {
        $user  = new User();
        $group = new Group('group');
        $user->addGroup($group);
        $this->dm->persist($user);
        $this->dm->persist($group);
        $this->dm->flush();

        $query = $this->dm
            ->getUnitOfWork()
            ->getDocumentPersister(User::class)
            ->getCriteriaPreparer()
            ->prepareQueryOrNewObj(['groups' => $group]);

        $expectedQuery = [
            'groups' => [
                '$elemMatch' => [
                    '$ref' => $this->dm->getDocumentCollection(Group::class)->getCollectionName(),
                    '$id' => new ObjectId($group->getId()),
                ],
            ],
        ];
        self::assertEquals($expectedQuery, $query);

        self::assertSame($user, $this->dm->getRepository(User::class)->findOneBy(['groups' => $group]));
    }

    public function testFindByRefManySimple(): void
    {
        $user  = new User();
        $group = new Group('group');
        $user->addGroupSimple($group);
        $this->dm->persist($user);
        $this->dm->persist($group);
        $this->dm->flush();
        self::assertSame($user, $this->dm->getRepository(User::class)->findOneBy(['groupsSimple' => $group]));
    }

    public function testFindByEmbedMany(): void
    {
        $user        = new User();
        $phonenumber = new Phonenumber('12345678');
        $user->addPhonenumber($phonenumber);
        $this->dm->persist($user);
        $this->dm->flush();
        self::assertSame($user, $this->dm->getRepository(User::class)->findOneBy(['phonenumbers' => $phonenumber]));
    }

    public function testFindOneByWithSort(): void
    {
        $george = new User();
        $george->setUsername('George');
        $andy = new User();
        $andy->setUsername('Andy');
        $this->dm->persist($george);
        $this->dm->persist($andy);
        $this->dm->flush();
        self::assertSame($andy, $this->dm->getRepository(User::class)->findOneBy([], ['username' => 'ASC']));
        self::assertSame($george, $this->dm->getRepository(User::class)->findOneBy([], ['username' => 'DESC']));
    }

    public function testFindByWithEnumSort(): void
    {
        $george = new User();
        $george->setUsername('George');
        $andy = new User();
        $andy->setUsername('Andy');
        $this->dm->persist($george);
        $this->dm->persist($andy);
        $this->dm->flush();

        $ascending = $this->dm->getRepository(User::class)->findBy([], ['username' => SortDirection::Ascending]);
        self::assertSame($andy, $ascending[0]);
        self::assertSame($george, $ascending[1]);

        $descending = $this->dm->getRepository(User::class)->findBy([], ['username' => SortDirection::Descending]);
        self::assertSame($george, $descending[0]);
        self::assertSame($andy, $descending[1]);
    }

    public function testFindOneByWithEnumSort(): void
    {
        $george = new User();
        $george->setUsername('George');
        $andy = new User();
        $andy->setUsername('Andy');
        $this->dm->persist($george);
        $this->dm->persist($andy);
        $this->dm->flush();

        self::assertSame($andy, $this->dm->getRepository(User::class)->findOneBy([], ['username' => SortDirection::Ascending]));
        self::assertSame($george, $this->dm->getRepository(User::class)->findOneBy([], ['username' => SortDirection::Descending]));
    }
}
