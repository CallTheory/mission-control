<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The customer's own Geocodio API key, used to turn an address into coordinates
     * for the map regions feature. Edited from the Geocodio tile on
     * System -> Integrations, alongside every other third-party credential.
     */
    public function up(): void
    {
        Schema::table('data_sources', function (Blueprint $table) {
            // text, not string: the serializing encrypter inflates a ~40-char key
            // well past 255 bytes.
            $table->text('geocodio_api_key')->nullable()
                ->comment('Encrypted at rest via the EncryptedSerialized cast');

            $table->boolean('geocodio_enabled')->default(false)
                ->comment('Whether address lookups are sent to Geocodio');
        });
    }

    public function down(): void
    {
        Schema::table('data_sources', function (Blueprint $table) {
            $table->dropColumn(['geocodio_api_key', 'geocodio_enabled']);
        });
    }
};
