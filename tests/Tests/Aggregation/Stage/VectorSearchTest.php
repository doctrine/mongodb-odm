<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB\Tests\Aggregation\Stage;

use Doctrine\ODM\MongoDB\Aggregation\Builder;
use Doctrine\ODM\MongoDB\Aggregation\Stage\VectorSearch;
use Doctrine\ODM\MongoDB\Tests\Aggregation\AggregationTestTrait;
use Doctrine\ODM\MongoDB\Tests\UnitTestCase;
use Documents\User;
use Documents\VectorEmbedding;
use InvalidArgumentException;
use MongoDB\BSON\Binary;
use MongoDB\BSON\VectorType;
use PHPUnit\Framework\Attributes\TestWith;

use function enum_exists;

class VectorSearchTest extends UnitTestCase
{
    use AggregationTestTrait;

    public function testEmptyStage(): void
    {
        [$stage] = $this->createVectorSearchStage();
        self::assertSame(['$vectorSearch' => []], $stage->getExpression());
    }

    public function testExact(): void
    {
        [$stage] = $this->createVectorSearchStage();
        $stage->exact(true);
        self::assertSame(['$vectorSearch' => ['exact' => true]], $stage->getExpression());
    }

    public function testFilterArray(): void
    {
        [$stage] = $this->createVectorSearchStage();
        $stage->filter(['status' => ['$ne' => 'inactive']]);
        self::assertSame(['$vectorSearch' => ['filter' => ['status' => ['$ne' => 'inactive']]]], $stage->getExpression());
    }

    public function testFilterExpr(): void
    {
        [$stage, $builder] = $this->createVectorSearchStage();
        $stage->filter($builder->matchExpr()->field('status')->notEqual('inactive'));
        self::assertSame(['$vectorSearch' => ['filter' => ['status' => ['$ne' => 'inactive']]]], $stage->getExpression());
    }

    public function testIndex(): void
    {
        [$stage] = $this->createVectorSearchStage();
        $stage->index('myIndex');
        self::assertSame(['$vectorSearch' => ['index' => 'myIndex']], $stage->getExpression());
    }

    public function testLimit(): void
    {
        [$stage] = $this->createVectorSearchStage();
        $stage->limit(10);
        self::assertSame(['$vectorSearch' => ['limit' => 10]], $stage->getExpression());
    }

    public function testNumCandidates(): void
    {
        [$stage] = $this->createVectorSearchStage();
        $stage->numCandidates(5);
        self::assertSame(['$vectorSearch' => ['numCandidates' => 5]], $stage->getExpression());
    }

    public function testModel(): void
    {
        [$stage] = $this->createVectorSearchStage();
        $stage->model('voyage-4');
        self::assertSame(['$vectorSearch' => ['model' => 'voyage-4']], $stage->getExpression());
    }

    public function testPath(): void
    {
        [$stage] = $this->createVectorSearchStage();
        $stage->path('vectorField');
        self::assertSame(['$vectorSearch' => ['path' => 'vectorField']], $stage->getExpression());
    }

    public function testQuery(): void
    {
        [$stage] = $this->createVectorSearchStage();
        $stage->query('semantic search text');
        self::assertSame(['$vectorSearch' => ['query' => 'semantic search text']], $stage->getExpression());
    }

    public function testPathIsPrepared(): void
    {
        [$stage] = $this->createVectorSearchStage(VectorEmbedding::class);
        $stage->path('vectorFloat');
        self::assertSame(['$vectorSearch' => ['path' => 'db_vector_float']], $stage->getExpression());
    }

    public function testQueryVector(): void
    {
        [$stage] = $this->createVectorSearchStage();
        $stage->queryVector([1, 2, 3]);
        self::assertSame(['$vectorSearch' => ['queryVector' => [1, 2, 3]]], $stage->getExpression());
    }

    public function testQueryVectorAcceptsBinary(): void
    {
        [$stage] = $this->createVectorSearchStage();
        if (enum_exists(VectorType::class)) {
            $binaryVector = Binary::fromVector([1, 2, 3], VectorType::Int8);
            self::assertInstanceOf(Binary::class, $binaryVector);
        } else {
            $binaryVector = new Binary("\x03\x00\x01\x02\x03", 9);
        }

        $stage->queryVector($binaryVector);
        self::assertSame(['$vectorSearch' => ['queryVector' => $binaryVector]], $stage->getExpression());
    }

    #[TestWith([new Binary("\x03\x00\x01\x02\x03", Binary::TYPE_GENERIC), 'Binary query vector must be of type 9 (Vector), got 0.'])]
    #[TestWith([[1 => 1, 2 => 3], 'Query vector must be a list of numbers, got an associative array.'])]
    #[TestWith([[], 'Query vector cannot be an empty array.'])]
    public function testQueryVectorInvalidType(mixed $queryVector, string $message): void
    {
        [$stage] = $this->createVectorSearchStage();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        $stage->queryVector($queryVector);
    }

    public function testQueryAfterQueryVectorThrows(): void
    {
        [$stage] = $this->createVectorSearchStage();
        $stage->queryVector([1, 2, 3]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot use both query() and queryVector()');
        $stage->query('search text');
    }

    public function testQueryVectorAfterQueryThrows(): void
    {
        [$stage] = $this->createVectorSearchStage();
        $stage->query('search text');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot use both query() and queryVector()');
        $stage->queryVector([1, 2, 3]);
    }

    public function testNumCandidatesAfterExactThrows(): void
    {
        [$stage] = $this->createVectorSearchStage();
        $stage->exact(true);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot use numCandidates() with exact(true)');
        $stage->numCandidates(10);
    }

    public function testExactAfterNumCandidatesThrows(): void
    {
        [$stage] = $this->createVectorSearchStage();
        $stage->numCandidates(10);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot use numCandidates() with exact(true)');
        $stage->exact(true);
    }

    public function testChainingAllOptions(): void
    {
        [$stage, $builder] = $this->createVectorSearchStage();
        $stage
            ->exact(false)
            ->filter($builder->matchExpr()->field('status')->notEqual('inactive'))
            ->index('idx')
            ->limit(7)
            ->numCandidates(3)
            ->path('vec')
            ->queryVector([0.1, 0.2]);
        self::assertSame([
            '$vectorSearch' => [
                'exact' => false,
                'filter' => ['status' => ['$ne' => 'inactive']],
                'index' => 'idx',
                'limit' => 7,
                'numCandidates' => 3,
                'path' => 'vec',
                'queryVector' => [0.1, 0.2],
            ],
        ], $stage->getExpression());
    }

    public function testChainingAutoEmbedOptions(): void
    {
        [$stage] = $this->createVectorSearchStage();
        $stage
            ->index('idx')
            ->path('vec')
            ->query('semantic search text')
            ->model('voyage-4');
        self::assertSame([
            '$vectorSearch' => [
                'index' => 'idx',
                'model' => 'voyage-4',
                'path' => 'vec',
                'query' => 'semantic search text',
            ],
        ], $stage->getExpression());
    }

    /**
     * @param class-string $className
     *
     * @return array{0: VectorSearch, 1: Builder}
     */
    private function createVectorSearchStage(string $className = User::class): array
    {
        return [
            new VectorSearch($builder = $this->getTestAggregationBuilder($className), $this->dm->getPersisterRegistry()->getDocumentPersister($className)),
            $builder,
        ];
    }
}
