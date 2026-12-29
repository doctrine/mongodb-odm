<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB\Tests\Persisters;

use Closure;
use Doctrine\ODM\MongoDB\Mapping\Annotations as ODM;
use Doctrine\ODM\MongoDB\Query\Builder;
use Doctrine\ODM\MongoDB\Tests\BaseTestCase;
use Doctrine\ODM\MongoDB\Types\ClosureToPHP;
use Doctrine\ODM\MongoDB\Types\Type;
use GeoJson\Geometry\Point;
use GeoJson\Geometry\Polygon;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

class DocumentPersisterGeoQueryTest extends BaseTestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $this->typeRegistry->register('strict_point', StrictPointType::class);
    }

    /** @param array<string, mixed> $expected */
    #[DataProvider('provideGeoQueries')]
    public function testGeoOperandsAreNotConverted(Closure $query, array $expected): void
    {
        $builder = $this->dm->createQueryBuilder(GeoQueryDocument::class);
        $query($builder->field('location'));

        self::assertSame(['location' => $expected], $builder->getQuery()->getQuery()['query']);
    }

    public static function provideGeoQueries(): iterable
    {
        $coordinates = [[[0, 0], [0, 1], [1, 1], [0, 0]]];
        $polygon     = new Polygon($coordinates);
        $geometry    = ['type' => 'Polygon', 'coordinates' => $coordinates];
        $point       = ['type' => 'Point', 'coordinates' => [1, 2]];

        yield 'geoWithin' => [
            static fn (Builder $builder) => $builder->geoWithin($polygon),
            ['$geoWithin' => ['$geometry' => $geometry]],
        ];

        yield 'geoWithinBox' => [
            static fn (Builder $builder) => $builder->geoWithinBox(0, 0, 1, 1),
            ['$geoWithin' => ['$box' => [[0.0, 0.0], [1.0, 1.0]]]],
        ];

        yield 'geoIntersects' => [
            static fn (Builder $builder) => $builder->geoIntersects($polygon),
            ['$geoIntersects' => ['$geometry' => $geometry]],
        ];

        yield 'near with GeoJSON point' => [
            static fn (Builder $builder) => $builder->near(new Point([1, 2]), null, 1.0, 5.0),
            ['$near' => ['$geometry' => $point, '$minDistance' => 1.0, '$maxDistance' => 5.0]],
        ];

        yield 'nearSphere with GeoJSON point' => [
            static fn (Builder $builder) => $builder->nearSphere(new Point([1, 2])),
            ['$nearSphere' => ['$geometry' => $point]],
        ];

        yield 'near with legacy coordinates' => [
            static fn (Builder $builder) => $builder->near(1, 2, 1.0, 5.0),
            ['$near' => [1, 2], '$minDistance' => 1.0, '$maxDistance' => 5.0],
        ];
    }

    public function testObjectPassedToGeoOperatorIsConverted(): void
    {
        $query = $this->dm
            ->getUnitOfWork()
            ->getDocumentPersister(GeoQueryDocument::class)
            ->prepareQueryOrNewObj(['location' => ['$near' => new Point([1, 2])]]);

        self::assertSame(['location' => ['$near' => ['type' => 'Point', 'coordinates' => [1, 2]]]], $query);
    }
}

#[ODM\Document]
class GeoQueryDocument
{
    #[ODM\Id]
    public ?string $id;

    #[ODM\Field(type: 'strict_point')]
    public ?Point $location;
}

class StrictPointType extends Type
{
    use ClosureToPHP;

    /** @return array<string, mixed> */
    public function convertToDatabaseValue($value): array
    {
        if (! $value instanceof Point) {
            throw new InvalidArgumentException('Expected a Point');
        }

        return $value->jsonSerialize();
    }
}
