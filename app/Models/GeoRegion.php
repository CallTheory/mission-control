<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\GeocodePrecision;
use App\Services\Geo\Exceptions\InvalidGeometryException;
use App\Services\Geo\RegionGeometry;
use Database\Factories\GeoRegionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A named map area scripts can ask about. Shared across the installation.
 *
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property list<string>|null $client_numbers
 * @property string $country
 * @property array<string, mixed> $geometry
 * @property list<array{address: string, lat: float, lng: float, formatted_address?: string|null, precision?: string}>|null $source_addresses
 * @property GeocodePrecision $min_precision
 * @property bool $is_active
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read User|null $creator
 * @property-read User|null $updater
 */
class GeoRegion extends Model
{
    /** @use HasFactory<GeoRegionFactory> */
    use HasFactory;

    use SoftDeletes;

    /** Lowercase letters, digits and single dashes; how scripts name a region. */
    public const SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    public const COUNTRIES = ['US' => 'United States', 'CA' => 'Canada'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'client_numbers' => 'array',
            'geometry' => 'array',
            'source_addresses' => 'array',
            'min_precision' => GeocodePrecision::class,
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // The slug is unique across deleted rows too (one index, every database).
        // Free it on delete so a new region can take the name.
        static::softDeleted(function (GeoRegion $region): void {
            $region->slug = mb_substr($region->slug, 0, 40).'--deleted-'.$region->id;
            $region->saveQuietly();
        });
    }

    /**
     * @param  Builder<GeoRegion>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * The active regions tagged with an Intelligent Series client number: the
     * client's service area, as scripts check it by client.
     *
     * Matched in PHP rather than with a JSON query so it behaves the same on every
     * database; an installation has tens of regions, not thousands.
     *
     * @return Collection<int, GeoRegion>
     */
    public static function activeForClient(string $clientNumber): Collection
    {
        return self::query()
            ->active()
            ->whereNotNull('client_numbers')
            ->orderBy('slug')
            ->get()
            ->filter(fn (GeoRegion $region): bool => in_array(
                $clientNumber,
                array_map('strval', $region->client_numbers ?? []),
                true,
            ))
            ->values();
    }

    /**
     * The saved boundary. Validated when it was saved (see RegionGeometry), so it
     * is loaded without repeating the expensive checks on every lookup.
     *
     * @throws InvalidGeometryException
     */
    public function boundary(): RegionGeometry
    {
        return RegionGeometry::fromStored($this->geometry);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
