<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * OAuth 2.1 for the MCP endpoint, so an AI client (Claude, ChatGPT, ...) can be connected
 * by URL and the user signs in through Mission Control instead of pasting an API token.
 *
 * The access tokens it issues are ordinary Sanctum personal access tokens with the single
 * ability "mcp" -- they show on the user's API Tokens page, and deleting one there
 * disconnects that client. These tables hold only what Sanctum does not:
 *
 *  - clients: self-registered by the AI client (RFC 7591 dynamic registration). Public
 *    clients only: no secrets, PKCE on every authorization.
 *  - authorization codes: single use, minutes long, bound to client, redirect URI, PKCE
 *    challenge and user.
 *  - refresh tokens: rotated on every use, and tied to the access token they last
 *    produced so that revoking that token on the API Tokens page ends the grant.
 *
 * Every secret is stored as a SHA-256 hash, as Sanctum stores its own tokens.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_oauth_clients', function (Blueprint $table) {
            $table->id();
            $table->string('client_id', 64)->unique();
            $table->string('name', 120);
            $table->json('redirect_uris');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('mcp_oauth_authorization_codes', function (Blueprint $table) {
            $table->id();
            $table->string('code_hash', 64)->unique();
            $table->foreignId('mcp_oauth_client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('redirect_uri');
            $table->string('code_challenge', 128);
            $table->timestamp('expires_at');
            $table->timestamps();
        });

        Schema::create('mcp_oauth_refresh_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('token_hash', 64)->unique();
            $table->foreignId('mcp_oauth_client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Not a foreign key: Sanctum owns that table, and a deleted token is exactly
            // the case this column exists to detect.
            $table->unsignedBigInteger('personal_access_token_id')->nullable()->index();
            $table->timestamp('expires_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_oauth_refresh_tokens');
        Schema::dropIfExists('mcp_oauth_authorization_codes');
        Schema::dropIfExists('mcp_oauth_clients');
    }
};
