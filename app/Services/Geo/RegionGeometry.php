<?php

declare(strict_types=1);

namespace App\Services\Geo;

use App\Services\Geo\Exceptions\InvalidGeometryException;

/**
 * A validated region boundary, and the two questions asked of it: is a point
 * inside, and how far is the point from the nearest edge.
 *
 * Always held as a GeoJSON MultiPolygon: a list of polygons, each a list of rings
 * (the first is the outline, any further rings are holes), each ring a closed list
 * of [longitude, latitude] positions. A plain Polygon is accepted and wrapped.
 *
 * The maths treats longitude/latitude as a flat plane. For areas the size of a
 * service region (tens of kilometres) the error is far below geocoding error. Not
 * supported: regions that cross the antimeridian (only the far western Aleutians
 * in the US and Canada).
 */
final class RegionGeometry
{
    /** Keeps the self-intersection check (quadratic in vertices) fast. */
    public const MAX_VERTICES = 2000;

    /** Mean Earth radius in metres (IUGG). */
    private const EARTH_RADIUS_M = 6371008.8;

    /** Degrees. About a millimetre: closer than this counts as on the edge. */
    private const BOUNDARY_EPSILON = 1e-8;

    /**
     * @param  list<list<list<array{0: float, 1: float}>>>  $polygons
     */
    private function __construct(private readonly array $polygons) {}

    /**
     * @param  array<mixed>  $geoJson  A GeoJSON Polygon or MultiPolygon geometry.
     *
     * @throws InvalidGeometryException
     */
    public static function fromGeoJson(array $geoJson): self
    {
        $type = $geoJson['type'] ?? null;
        $coordinates = $geoJson['coordinates'] ?? null;

        if (! is_array($coordinates)) {
            throw new InvalidGeometryException('The boundary has no coordinates.');
        }

        $polygons = match ($type) {
            'Polygon' => [$coordinates],
            'MultiPolygon' => $coordinates,
            default => throw new InvalidGeometryException('The boundary must be a Polygon or MultiPolygon.'),
        };

        if ($polygons === []) {
            throw new InvalidGeometryException('The boundary has no shapes.');
        }

        $clean = [];
        $vertices = 0;

        foreach (array_values($polygons) as $p => $rings) {
            if (! is_array($rings) || $rings === []) {
                throw new InvalidGeometryException('Shape '.($p + 1).' has no outline.');
            }

            $cleanRings = [];

            foreach (array_values($rings) as $r => $ring) {
                $label = 'Shape '.($p + 1).($r === 0 ? ' outline' : ' hole '.$r);
                $ring = self::cleanRing($ring, $label);
                $vertices += count($ring) - 1;

                if ($vertices > self::MAX_VERTICES) {
                    throw new InvalidGeometryException('The boundary has more than '.self::MAX_VERTICES.' points.');
                }

                // Crossing first: a symmetrical bow-tie also has zero net area, and
                // "crosses itself" is the message that tells someone how to fix it.
                self::assertSimple($ring, $label);

                if (abs(self::signedArea(array_slice($ring, 0, -1))) < 1e-14) {
                    throw new InvalidGeometryException($label.' has no area: its points are in a straight line.');
                }

                $cleanRings[] = $ring;
            }

            $clean[] = $cleanRings;
        }

        return new self($clean);
    }

    /**
     * Loads a boundary that was validated by fromGeoJson() when it was saved.
     *
     * Skips the self-crossing check, which is quadratic in the number of points and
     * would otherwise run on every API request: about a second for a 2,000-point
     * region. Still type-checks the structure, so a hand-edited row fails loudly
     * rather than producing wrong answers.
     *
     * @param  array<mixed>  $geoJson
     *
     * @throws InvalidGeometryException
     */
    public static function fromStored(array $geoJson): self
    {
        if (($geoJson['type'] ?? null) !== 'MultiPolygon' || ! is_array($geoJson['coordinates'] ?? null)) {
            throw new InvalidGeometryException('The stored boundary is not a MultiPolygon.');
        }

        $polygons = [];

        foreach ($geoJson['coordinates'] as $rings) {
            $clean = [];

            foreach ((array) $rings as $ring) {
                $points = [];

                foreach ((array) $ring as $position) {
                    if (! is_array($position) || ! isset($position[0], $position[1])) {
                        throw new InvalidGeometryException('The stored boundary has a malformed point.');
                    }

                    $points[] = [(float) $position[0], (float) $position[1]];
                }

                if (count($points) < 4) {
                    throw new InvalidGeometryException('The stored boundary has a ring with too few points.');
                }

                $clean[] = $points;
            }

            if ($clean === []) {
                throw new InvalidGeometryException('The stored boundary has an empty shape.');
            }

            $polygons[] = $clean;
        }

        if ($polygons === []) {
            throw new InvalidGeometryException('The stored boundary has no shapes.');
        }

        return new self($polygons);
    }

    /**
     * Builds a single-shape boundary from points in order, as when a region is
     * defined by listing the addresses at its corners.
     *
     * @param  list<array{lat: float, lng: float}>  $points
     *
     * @throws InvalidGeometryException
     */
    public static function fromPoints(array $points): self
    {
        $ring = array_map(fn (array $point): array => [$point['lng'], $point['lat']], $points);

        return self::fromGeoJson(['type' => 'Polygon', 'coordinates' => [$ring]]);
    }

    /**
     * @return array{type: 'MultiPolygon', coordinates: list<list<list<array{0: float, 1: float}>>>}
     */
    public function toGeoJson(): array
    {
        return ['type' => 'MultiPolygon', 'coordinates' => $this->polygons];
    }

    public function vertexCount(): int
    {
        $count = 0;

        foreach ($this->polygons as $rings) {
            foreach ($rings as $ring) {
                $count += count($ring) - 1;
            }
        }

        return $count;
    }

    /**
     * Inside any shape's outline and not inside one of its holes. A point exactly
     * on any edge (outline or hole) counts as inside: the boundary belongs to the
     * region.
     */
    public function contains(float $lat, float $lng): bool
    {
        foreach ($this->polygons as $rings) {
            foreach ($rings as $ring) {
                if (self::onRing($ring, $lng, $lat)) {
                    return true;
                }
            }

            if (! self::insideRing($rings[0], $lng, $lat)) {
                continue;
            }

            $inHole = false;

            foreach (array_slice($rings, 1) as $hole) {
                if (self::insideRing($hole, $lng, $lat)) {
                    $inHole = true;
                    break;
                }
            }

            if (! $inHole) {
                return true;
            }
        }

        return false;
    }

    /**
     * Metres from the point to the nearest edge of any outline or hole, whether the
     * point is inside or out. Lets a script treat a near-boundary answer with care,
     * since an interpolated address can be off by tens of metres.
     */
    public function distanceToEdgeMeters(float $lat, float $lng): float
    {
        // Project onto a local flat plane centred on the point: x east, y north, metres.
        $metresPerDegree = self::EARTH_RADIUS_M * M_PI / 180;
        $cosLat = cos(deg2rad($lat));

        $project = fn (array $pos): array => [
            ($pos[0] - $lng) * $metresPerDegree * $cosLat,
            ($pos[1] - $lat) * $metresPerDegree,
        ];

        $best = INF;

        foreach ($this->polygons as $rings) {
            foreach ($rings as $ring) {
                for ($i = 0, $n = count($ring) - 1; $i < $n; $i++) {
                    [$ax, $ay] = $project($ring[$i]);
                    [$bx, $by] = $project($ring[$i + 1]);
                    $best = min($best, self::distanceToSegment(0.0, 0.0, $ax, $ay, $bx, $by));
                }
            }
        }

        return $best;
    }

    /**
     * Validates one ring and returns it closed, as floats, with repeated
     * consecutive points removed.
     *
     * @return list<array{0: float, 1: float}>
     */
    private static function cleanRing(mixed $ring, string $label): array
    {
        if (! is_array($ring)) {
            throw new InvalidGeometryException($label.' is not a list of points.');
        }

        $points = [];

        foreach ($ring as $position) {
            if (! is_array($position) || ! isset($position[0], $position[1])
                || ! is_numeric($position[0]) || ! is_numeric($position[1])) {
                throw new InvalidGeometryException($label.' has a point that is not a [longitude, latitude] pair.');
            }

            $lng = (float) $position[0];
            $lat = (float) $position[1];

            if (! is_finite($lng) || ! is_finite($lat) || $lng < -180 || $lng > 180 || $lat < -90 || $lat > 90) {
                throw new InvalidGeometryException($label.' has a point outside valid latitude/longitude.');
            }

            $last = end($points);

            if ($last === false || $last[0] !== $lng || $last[1] !== $lat) {
                $points[] = [$lng, $lat];
            }
        }

        // GeoJSON rings repeat the first point at the end; drop it if present
        // and add it back once, so open and closed input are treated alike.
        if (count($points) > 1 && $points[0] === $points[count($points) - 1]) {
            array_pop($points);
        }

        if (count($points) < 3) {
            throw new InvalidGeometryException($label.' needs at least 3 distinct points.');
        }

        $points[] = $points[0];

        return $points;
    }

    /**
     * Rejects a ring whose edges cross or touch anywhere other than where
     * neighbouring edges meet. Usually means corners were given out of order,
     * which draws a bow-tie instead of the intended area.
     *
     * @param  list<array{0: float, 1: float}>  $ring  Closed.
     */
    private static function assertSimple(array $ring, string $label): void
    {
        $edges = count($ring) - 1;

        // Each edge's bounding box, so pairs that cannot touch are skipped
        // without the full test.
        $boxes = [];

        for ($i = 0; $i < $edges; $i++) {
            $boxes[$i] = [
                min($ring[$i][0], $ring[$i + 1][0]), max($ring[$i][0], $ring[$i + 1][0]),
                min($ring[$i][1], $ring[$i + 1][1]), max($ring[$i][1], $ring[$i + 1][1]),
            ];
        }

        for ($i = 0; $i < $edges; $i++) {
            [$minX, $maxX, $minY, $maxY] = $boxes[$i];

            for ($j = $i + 1; $j < $edges; $j++) {
                // Neighbours share a corner by design, including last-with-first.
                if ($j === $i + 1 || ($i === 0 && $j === $edges - 1)) {
                    continue;
                }

                $other = $boxes[$j];

                if ($other[0] > $maxX || $other[1] < $minX || $other[2] > $maxY || $other[3] < $minY) {
                    continue;
                }

                if (self::segmentsIntersect($ring[$i], $ring[$i + 1], $ring[$j], $ring[$j + 1])) {
                    throw new InvalidGeometryException(
                        $label.' crosses itself between points '.($i + 1).'-'.($i + 2)
                        .' and '.($j + 1).'-'.(($j + 1) % $edges + 1)
                        .'. Check the points are in order around the edge.'
                    );
                }
            }
        }
    }

    /**
     * @param  list<array{0: float, 1: float}>  $points  Open (first point not repeated).
     */
    private static function signedArea(array $points): float
    {
        $sum = 0.0;
        $n = count($points);

        for ($i = 0; $i < $n; $i++) {
            [$x1, $y1] = $points[$i];
            [$x2, $y2] = $points[($i + 1) % $n];
            $sum += $x1 * $y2 - $x2 * $y1;
        }

        return $sum / 2;
    }

    /**
     * Even-odd ray cast to the east.
     *
     * @param  list<array{0: float, 1: float}>  $ring  Closed.
     */
    private static function insideRing(array $ring, float $x, float $y): bool
    {
        $inside = false;

        for ($i = 0, $n = count($ring) - 1; $i < $n; $i++) {
            [$x1, $y1] = $ring[$i];
            [$x2, $y2] = $ring[$i + 1];

            if (($y1 > $y) !== ($y2 > $y)) {
                $crossX = $x1 + ($y - $y1) * ($x2 - $x1) / ($y2 - $y1);

                if ($x < $crossX) {
                    $inside = ! $inside;
                }
            }
        }

        return $inside;
    }

    /**
     * @param  list<array{0: float, 1: float}>  $ring  Closed.
     */
    private static function onRing(array $ring, float $x, float $y): bool
    {
        for ($i = 0, $n = count($ring) - 1; $i < $n; $i++) {
            [$x1, $y1] = $ring[$i];
            [$x2, $y2] = $ring[$i + 1];

            if (self::distanceToSegment($x, $y, $x1, $y1, $x2, $y2) <= self::BOUNDARY_EPSILON) {
                return true;
            }
        }

        return false;
    }

    private static function distanceToSegment(float $px, float $py, float $ax, float $ay, float $bx, float $by): float
    {
        $dx = $bx - $ax;
        $dy = $by - $ay;
        $lengthSquared = $dx * $dx + $dy * $dy;

        $t = $lengthSquared > 0
            ? max(0.0, min(1.0, (($px - $ax) * $dx + ($py - $ay) * $dy) / $lengthSquared))
            : 0.0;

        return hypot($px - ($ax + $t * $dx), $py - ($ay + $t * $dy));
    }

    /**
     * @param  array{0: float, 1: float}  $p1
     * @param  array{0: float, 1: float}  $p2
     * @param  array{0: float, 1: float}  $q1
     * @param  array{0: float, 1: float}  $q2
     */
    private static function segmentsIntersect(array $p1, array $p2, array $q1, array $q2): bool
    {
        $d1 = self::orientation($q1, $q2, $p1);
        $d2 = self::orientation($q1, $q2, $p2);
        $d3 = self::orientation($p1, $p2, $q1);
        $d4 = self::orientation($p1, $p2, $q2);

        if ((($d1 > 0 && $d2 < 0) || ($d1 < 0 && $d2 > 0))
            && (($d3 > 0 && $d4 < 0) || ($d3 < 0 && $d4 > 0))) {
            return true;
        }

        // Touching or overlapping: an endpoint lies on the other segment.
        return ($d1 == 0 && self::onSegment($q1, $q2, $p1))
            || ($d2 == 0 && self::onSegment($q1, $q2, $p2))
            || ($d3 == 0 && self::onSegment($p1, $p2, $q1))
            || ($d4 == 0 && self::onSegment($p1, $p2, $q2));
    }

    /**
     * @param  array{0: float, 1: float}  $a
     * @param  array{0: float, 1: float}  $b
     * @param  array{0: float, 1: float}  $c
     */
    private static function orientation(array $a, array $b, array $c): float
    {
        return ($b[0] - $a[0]) * ($c[1] - $a[1]) - ($b[1] - $a[1]) * ($c[0] - $a[0]);
    }

    /**
     * Whether $c, already known to be collinear with a-b, lies within the segment.
     *
     * @param  array{0: float, 1: float}  $a
     * @param  array{0: float, 1: float}  $b
     * @param  array{0: float, 1: float}  $c
     */
    private static function onSegment(array $a, array $b, array $c): bool
    {
        return $c[0] >= min($a[0], $b[0]) && $c[0] <= max($a[0], $b[0])
            && $c[1] >= min($a[1], $b[1]) && $c[1] <= max($a[1], $b[1]);
    }
}
