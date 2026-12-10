<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Map regions: named areas an Intelligent Series script can ask about ("is this
     * address inside north-dispatch-zone?").
     *
     * One set for the whole installation, like the WCTP gateway, not team-owned:
     * the API answers scripts that carry no team context. The boundary is GeoJSON
     * held in a JSON column and tested in PHP rather than with database spatial
     * types, so it behaves the same on MySQL, PostgreSQL and the SQLite test suite.
     */
    public function up(): void
    {
        Schema::create('geo_regions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug', 64)->unique()
                ->comment('The name scripts use in /api/regions/{slug}/contains');
            $table->text('description')->nullable();
            $table->json('client_numbers')->nullable()
                ->comment('Intelligent Series client numbers this region is used for; for organizing only');
            $table->char('country', 2)->default('US')
                ->comment('US or CA: the country addresses are looked up in');
            $table->json('geometry')
                ->comment('GeoJSON MultiPolygon, [longitude, latitude] order');
            $table->json('source_addresses')->nullable()
                ->comment('The addresses the boundary was built from, when it was built that way');
            $table->string('min_precision', 16)->default('address')
                ->comment('Least precise address match accepted: rooftop, address or street');
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('geo_regions');
    }
};
