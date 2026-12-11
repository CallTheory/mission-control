<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Successful address lookups, so a script asking about the same address twice
     * does not spend a second Geocodio lookup or wait on the network again.
     *
     * Keyed by a hash of the normalized address rather than the address itself:
     * the hash is all a lookup needs, and it keeps caller addresses out of a plain
     * text column. Rows expire and are pruned daily (model:prune).
     */
    public function up(): void
    {
        Schema::create('geocode_cache', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 32);
            $table->char('country', 2);
            $table->char('query_hash', 64)->unique()
                ->comment('sha256 of provider, country and the normalized address');
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->string('formatted_address', 512)->nullable();
            $table->string('precision', 16);
            $table->string('accuracy_type', 32);
            $table->decimal('accuracy', 4, 3)->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('geocode_cache');
    }
};
