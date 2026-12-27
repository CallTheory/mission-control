<?php

declare(strict_types=1);

namespace App\Services\Geo;

/**
 * The answer to "is this address inside any of this client's regions?"
 */
final readonly class ClientRegionCheckResult
{
    /**
     * @param  non-empty-list<RegionCheckResult>  $results  One per region that accepted the match.
     */
    public function __construct(
        public string $clientNumber,
        public array $results,
    ) {}

    public function inside(): bool
    {
        return $this->insideResults() !== [];
    }

    /**
     * @return list<RegionCheckResult>
     */
    public function insideResults(): array
    {
        return array_values(array_filter($this->results, fn (RegionCheckResult $r): bool => $r->inside));
    }

    /**
     * The region the answer rests on. Inside: the one the address is deepest in,
     * so distance_to_edge_m is how far it is from leaving the service area (as
     * near as one region can say). Outside: the nearest region.
     */
    public function basis(): RegionCheckResult
    {
        $inside = $this->insideResults();

        if ($inside !== []) {
            usort($inside, fn (RegionCheckResult $a, RegionCheckResult $b): int => $b->distanceToEdgeMeters <=> $a->distanceToEdgeMeters);

            return $inside[0];
        }

        $all = $this->results;
        usort($all, fn (RegionCheckResult $a, RegionCheckResult $b): int => $a->distanceToEdgeMeters <=> $b->distanceToEdgeMeters);

        return $all[0];
    }

    /**
     * The JSON body the client API returns on a 200.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $basis = $this->basis();

        return [
            'inside' => $this->inside(),
            'client' => $this->clientNumber,
            'regions' => array_map(fn (RegionCheckResult $r): string => $r->region->slug, $this->insideResults()),
            'region' => $basis->region->slug,
            'matched_address' => $basis->location->formattedAddress,
            'latitude' => $basis->location->latitude,
            'longitude' => $basis->location->longitude,
            'precision' => $basis->location->precision->value,
            'distance_to_edge_m' => round($basis->distanceToEdgeMeters, 1),
        ];
    }
}
