<?php

declare(strict_types=1);

namespace App\Models\Mcp;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $code_hash
 * @property int $mcp_oauth_client_id
 * @property int $user_id
 * @property string $redirect_uri
 * @property string $code_challenge
 * @property Carbon $expires_at
 * @property-read OAuthClient|null $client
 * @property-read User|null $user
 */
class OAuthAuthorizationCode extends Model
{
    use MassPrunable;

    protected $table = 'mcp_oauth_authorization_codes';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(OAuthClient::class, 'mcp_oauth_client_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function prunable(): Builder
    {
        return static::where('expires_at', '<', now());
    }
}
