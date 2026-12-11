<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\GeocodePrecision;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $provider
 * @property string $country
 * @property string $query_hash
 * @property string $latitude
 * @property string $longitude
 * @property string|null $formatted_address
 * @property GeocodePrecision $precision
 * @property string $accuracy_type
 * @property string|null $accuracy
 * @property Carbon $expires_at
 */
class GeocodeCacheEntry extends Model
{
    use MassPrunable;

    protected $table = 'geocode_cache';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'precision' => GeocodePrecision::class,
            'expires_at' => 'datetime',
        ];
    }

    public function prunable(): Builder
    {
        return static::where('expires_at', '<', now());
    }
}
