<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Geo;

use App\Services\Geo\Exceptions\InvalidGeometryException;
use App\Services\Geo\RegionGeometry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RegionGeometryTest extends TestCase
{
    /** A 0.02° x 0.01° box over Arlington, VA (about 1.7 km x 1.1 km). */
    private const BOX = [[-77.10, 38.88], [-77.08, 38.88], [-77.08, 38.89], [-77.10, 38.89], [-77.10, 38.88]];

    private static function polygon(array ...$rings): RegionGeometry
    {
        return RegionGeometry::fromGeoJson(['type' => 'Polygon', 'coordinates' => $rings]);
    }

    public function test_points_inside_and_outside_a_box(): void
    {
        $box = self::polygon(self::BOX);

        $this->assertTrue($box->contains(38.885, -77.09));
        $this->assertFalse($box->contains(38.895, -77.09));   // north
        $this->assertFalse($box->contains(38.885, -77.07));   // east
        $this->assertFalse($box->contains(38.875, -77.09));   // south
        $this->assertFalse($box->contains(38.885, -77.11));   // west
    }

    public function test_edges_and_corners_count_as_inside(): void
    {
        $box = self::polygon(self::BOX);

        $this->assertTrue($box->contains(38.88, -77.09));     // bottom edge
        $this->assertTrue($box->contains(38.885, -77.08));    // right edge
        $this->assertTrue($box->contains(38.89, -77.10));     // corner
    }

    public function test_a_concave_shape(): void
    {
        // A U shape: the notch in the middle of the top is outside.
        $u = self::polygon([
            [0, 0], [3, 0], [3, 3], [2, 3], [2, 1], [1, 1], [1, 3], [0, 3], [0, 0],
        ]);

        $this->assertTrue($u->contains(0.5, 0.5));    // bottom bar
        $this->assertTrue($u->contains(2.0, 0.5));    // left arm (lat 2, lng 0.5)
        $this->assertTrue($u->contains(2.0, 2.5));    // right arm
        $this->assertFalse($u->contains(2.0, 1.5));   // the notch
    }

    public function test_a_point_level_with_a_vertex_is_not_double_counted(): void
    {
        // A diamond: a ray from a point level with the east and west vertices
        // passes through vertices, the classic ray-casting trap.
        $diamond = self::polygon([[0, -1], [1, 0], [0, 1], [-1, 0], [0, -1]]);

        $this->assertTrue($diamond->contains(0.0, 0.0));
        $this->assertFalse($diamond->contains(0.0, -2.0));
        $this->assertFalse($diamond->contains(0.0, 2.0));
    }

    public function test_a_hole_is_outside(): void
    {
        $donut = self::polygon(
            [[0, 0], [10, 0], [10, 10], [0, 10], [0, 0]],
            [[4, 4], [6, 4], [6, 6], [4, 6], [4, 4]],
        );

        $this->assertTrue($donut->contains(2, 2));
        $this->assertFalse($donut->contains(5, 5));
        $this->assertTrue($donut->contains(4, 5));    // on the hole's edge: boundary belongs to the region
    }

    public function test_multiple_shapes(): void
    {
        $two = RegionGeometry::fromGeoJson(['type' => 'MultiPolygon', 'coordinates' => [
            [[[0, 0], [1, 0], [1, 1], [0, 1], [0, 0]]],
            [[[5, 5], [6, 5], [6, 6], [5, 6], [5, 5]]],
        ]]);

        $this->assertTrue($two->contains(0.5, 0.5));
        $this->assertTrue($two->contains(5.5, 5.5));
        $this->assertFalse($two->contains(3, 3));
    }

    public function test_open_and_closed_rings_are_the_same(): void
    {
        $open = self::polygon(array_slice(self::BOX, 0, 4));
        $closed = self::polygon(self::BOX);

        $this->assertSame($closed->toGeoJson(), $open->toGeoJson());
        $this->assertSame(4, $open->vertexCount());
    }

    public function test_a_polygon_is_stored_as_a_multipolygon(): void
    {
        $geoJson = self::polygon(self::BOX)->toGeoJson();

        $this->assertSame('MultiPolygon', $geoJson['type']);
        $this->assertCount(1, $geoJson['coordinates']);
        $this->assertSame([-77.10, 38.88], $geoJson['coordinates'][0][0][0]);
    }

    public function test_from_points_builds_a_shape_from_corners_in_order(): void
    {
        $shape = RegionGeometry::fromPoints([
            ['lat' => 38.88, 'lng' => -77.10],
            ['lat' => 38.88, 'lng' => -77.08],
            ['lat' => 38.89, 'lng' => -77.08],
        ]);

        $this->assertSame(3, $shape->vertexCount());
        $this->assertTrue($shape->contains(38.882, -77.085));
    }

    public function test_distance_to_edge(): void
    {
        $box = self::polygon(self::BOX);

        // Centre of the box: the north and south edges are 0.005° of latitude away,
        // about 556 m. The east/west edges are 0.01° of longitude, about 866 m here.
        $this->assertEqualsWithDelta(556, $box->distanceToEdgeMeters(38.885, -77.09), 2);

        // Outside, 0.001° of latitude (about 111 m) north of the top edge.
        $this->assertEqualsWithDelta(111, $box->distanceToEdgeMeters(38.891, -77.09), 1);

        // On the edge.
        $this->assertEqualsWithDelta(0, $box->distanceToEdgeMeters(38.88, -77.09), 0.01);
    }

    public function test_distance_counts_hole_edges(): void
    {
        $donut = self::polygon(
            [[0, 0], [10, 0], [10, 10], [0, 10], [0, 0]],
            [[4, 4], [6, 4], [6, 6], [4, 6], [4, 4]],
        );

        // At (lat 5, lng 3.9), the hole's west edge (lng 4) is far closer than the outline.
        $this->assertLessThan(15_000, $donut->distanceToEdgeMeters(5, 3.9));
    }

    /**
     * @return array<string, array{array<mixed>, string}>
     */
    public static function invalid(): array
    {
        return [
            'not a polygon' => [['type' => 'Point', 'coordinates' => [0, 0]], 'Polygon or MultiPolygon'],
            'no coordinates' => [['type' => 'Polygon'], 'no coordinates'],
            'empty multipolygon' => [['type' => 'MultiPolygon', 'coordinates' => []], 'no shapes'],
            'two points' => [['type' => 'Polygon', 'coordinates' => [[[0, 0], [1, 1], [0, 0]]]], 'at least 3 distinct points'],
            'repeated points only' => [['type' => 'Polygon', 'coordinates' => [[[0, 0], [0, 0], [1, 1], [1, 1]]]], 'at least 3 distinct points'],
            'straight line' => [['type' => 'Polygon', 'coordinates' => [[[0, 0], [1, 1], [2, 2], [0, 0]]]], 'straight line'],
            'latitude out of range' => [['type' => 'Polygon', 'coordinates' => [[[0, 0], [1, 95], [2, 0]]]], 'outside valid'],
            'longitude out of range' => [['type' => 'Polygon', 'coordinates' => [[[0, 0], [190, 1], [2, 0]]]], 'outside valid'],
            'not a pair' => [['type' => 'Polygon', 'coordinates' => [[[0, 0], ['a', 'b'], [2, 0]]]], '[longitude, latitude]'],
            'bow tie' => [['type' => 'Polygon', 'coordinates' => [[[0, 0], [1, 1], [1, 0], [0, 1], [0, 0]]]], 'crosses itself'],
            'touching itself' => [['type' => 'Polygon', 'coordinates' => [[[0, 0], [4, 0], [4, 4], [2, 0], [0, 4], [0, 0]]]], 'crosses itself'],
        ];
    }

    #[DataProvider('invalid')]
    public function test_invalid_boundaries_are_rejected(array $geoJson, string $message): void
    {
        $this->expectException(InvalidGeometryException::class);
        $this->expectExceptionMessage($message);

        RegionGeometry::fromGeoJson($geoJson);
    }

    public function test_too_many_points_are_rejected(): void
    {
        $ring = [];
        $n = RegionGeometry::MAX_VERTICES + 1;

        for ($i = 0; $i < $n; $i++) {
            $angle = 2 * M_PI * $i / $n;
            $ring[] = [cos($angle), sin($angle)];
        }

        $this->expectException(InvalidGeometryException::class);
        $this->expectExceptionMessage('more than');

        self::polygon($ring);
    }

    public function test_a_large_valid_circle_is_accepted(): void
    {
        $ring = [];
        $n = 500;

        for ($i = 0; $i < $n; $i++) {
            $angle = 2 * M_PI * $i / $n;
            $ring[] = [-77.09 + 0.01 * cos($angle), 38.885 + 0.01 * sin($angle)];
        }

        $circle = self::polygon($ring);

        $this->assertTrue($circle->contains(38.885, -77.09));
        $this->assertFalse($circle->contains(38.9, -77.09));
    }

    public function test_a_stored_boundary_round_trips(): void
    {
        $original = self::polygon(self::BOX);
        $loaded = RegionGeometry::fromStored($original->toGeoJson());

        $this->assertSame($original->toGeoJson(), $loaded->toGeoJson());
        $this->assertTrue($loaded->contains(38.885, -77.09));
    }

    /**
     * @return array<string, array{array<mixed>}>
     */
    public static function malformedStored(): array
    {
        return [
            'polygon, not multipolygon' => [['type' => 'Polygon', 'coordinates' => [self::BOX]]],
            'no coordinates' => [['type' => 'MultiPolygon']],
            'no shapes' => [['type' => 'MultiPolygon', 'coordinates' => []]],
            'empty shape' => [['type' => 'MultiPolygon', 'coordinates' => [[]]]],
            'short ring' => [['type' => 'MultiPolygon', 'coordinates' => [[[[0, 0], [1, 0], [0, 0]]]]]],
            'bad point' => [['type' => 'MultiPolygon', 'coordinates' => [[[[0, 0], 'x', [1, 1], [0, 0]]]]]],
        ];
    }

    #[DataProvider('malformedStored')]
    public function test_a_malformed_stored_boundary_fails_loudly(array $geoJson): void
    {
        $this->expectException(InvalidGeometryException::class);

        RegionGeometry::fromStored($geoJson);
    }
}
