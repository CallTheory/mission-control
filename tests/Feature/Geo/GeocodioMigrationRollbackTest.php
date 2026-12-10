<?php

declare(strict_types=1);

namespace Tests\Feature\Geo;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class GeocodioMigrationRollbackTest extends TestCase
{
    use RefreshDatabase;

    /** The migrations this phase owns, in the order they run. */
    private const PATHS = [
        'database/migrations/2026_12_10_000001_add_geocodio_to_data_sources.php',
        'database/migrations/2026_12_10_000002_create_geocode_cache_table.php',
    ];

    public function test_up_creates_every_column_the_feature_reads(): void
    {
        foreach (['geocodio_api_key', 'geocodio_enabled'] as $column) {
            $this->assertTrue(Schema::hasColumn('data_sources', $column), "missing column {$column}");
        }

        foreach ([
            'provider', 'country', 'query_hash', 'latitude', 'longitude', 'formatted_address',
            'precision', 'accuracy_type', 'accuracy', 'expires_at',
        ] as $column) {
            $this->assertTrue(Schema::hasColumn('geocode_cache', $column), "missing column {$column}");
        }
    }

    /**
     * Rolled back by path rather than by --step, so appending an unrelated migration
     * later cannot silently change which ones this covers.
     */
    public function test_migrations_roll_back_cleanly(): void
    {
        $this->artisan('migrate:rollback', ['--path' => self::PATHS])->assertSuccessful();

        $this->assertFalse(Schema::hasTable('geocode_cache'));
        $this->assertFalse(Schema::hasColumn('data_sources', 'geocodio_api_key'));
        $this->assertFalse(Schema::hasColumn('data_sources', 'geocodio_enabled'));

        $this->artisan('migrate')->assertSuccessful();

        $this->assertTrue(Schema::hasTable('geocode_cache'));
        $this->assertTrue(Schema::hasColumn('data_sources', 'geocodio_api_key'));
    }
}
