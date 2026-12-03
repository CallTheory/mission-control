<?php

namespace App\Models\System;

use App\Casts\EncryptedSerialized;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string|null $switch_data_timezone
 * @property bool $mcp_enabled
 * @property int|null $mcp_rate_limit
 * @property int|null $mcp_timeout
 * @property array|null $mcp_allowed_tools
 * @property bool $mcp_logging_enabled
 * @property string|null $mcp_log_level
 * @property int|null $mcp_max_response_size
 * @property bool $mcp_require_team_context
 * @property array|null $mcp_cors_origins
 * @property int|null $saml2_enabled
 * @property string|null $saml2_metadata_url
 * @property string|null $saml2_metadata_xml
 * @property int|null $saml2_sp_sign_assertions
 * @property string|null $saml2_sp_certificate
 * @property string|null $saml2_sp_private_key
 * @property bool|null $saml2_stateless_redirect
 * @property bool|null $saml2_stateless_callback
 * @property string|null $api_whitelist
 * @property bool|null $require_api_tokens
 * @property string|null $board_check_people_praise_export_method
 * @property string|null $better_emails_canspam_address
 * @property string|null $better_emails_canspam_address2
 * @property string|null $better_emails_canspam_city
 * @property string|null $better_emails_canspam_state
 * @property string|null $better_emails_canspam_postal
 * @property string|null $better_emails_canspam_country
 * @property string|null $better_emails_canspam_email
 * @property string|null $better_emails_canspam_phone
 * @property string|null $better_emails_canspam_company
 * @property bool $observability_errors_enabled
 * @property string|null $observability_errors_dsn
 * @property string|null $observability_environment
 * @property string|null $observability_release
 * @property float $observability_errors_sample_rate
 * @property Carbon|null $observability_last_test_at
 * @property string|null $observability_last_test_status
 * @property bool $observability_tracing_enabled
 * @property string|null $observability_tracing_endpoint
 * @property string|null $observability_tracing_protocol
 * @property string|null $observability_tracing_auth_username
 * @property string|null $observability_tracing_auth_token
 * @property string|null $observability_tracing_service_name
 * @property float|null $observability_tracing_sample_rate
 * @property bool $observability_tracing_db_spans_enabled
 * @property int|null $observability_tracing_db_slow_query_ms
 * @property int|null $observability_tracing_export_timeout_ms
 * @property bool $azure_tokens_alert_enabled
 * @property string|null $azure_tokens_alert_recipients
 */
class Settings extends Model
{
    use HasFactory;

    protected $fillable = [
        'switch_data_timezone',
        'mcp_enabled',
        'mcp_rate_limit',
        'mcp_timeout',
        'mcp_allowed_tools',
        'mcp_logging_enabled',
        'mcp_log_level',
        'mcp_max_response_size',
        'mcp_require_team_context',
        'mcp_cors_origins',
        'observability_errors_enabled',
        'observability_environment',
        'observability_release',
        'observability_errors_sample_rate',
        'observability_last_test_at',
        'observability_last_test_status',
        'observability_tracing_enabled',
        'observability_tracing_endpoint',
        'observability_tracing_protocol',
        'observability_tracing_auth_username',
        'observability_tracing_service_name',
        'observability_tracing_sample_rate',
        'observability_tracing_db_spans_enabled',
        'observability_tracing_db_slow_query_ms',
        'observability_tracing_export_timeout_ms',
        'azure_tokens_alert_enabled',
        'azure_tokens_alert_recipients',
        'auth_enforce_linked_sso',
        'auth_require_sso_or_2fa',
    ];

    /**
     * Credentials are encrypted at rest and transparent to callers: read and
     * write PLAINTEXT, never encrypt()/decrypt() around them.
     *
     * @var list<string>
     */
    protected $hidden = [
        'saml2_metadata_xml',
        'saml2_sp_certificate',
        'saml2_sp_private_key',
        'observability_errors_dsn',
        'observability_tracing_auth_token',
    ];

    protected $casts = [
        'saml2_metadata_xml' => EncryptedSerialized::class,
        'saml2_sp_certificate' => EncryptedSerialized::class,
        'saml2_sp_private_key' => EncryptedSerialized::class,
        'auth_enforce_linked_sso' => 'boolean',
        'auth_require_sso_or_2fa' => 'boolean',
        'mcp_enabled' => 'boolean',
        'mcp_logging_enabled' => 'boolean',
        'mcp_require_team_context' => 'boolean',
        'mcp_allowed_tools' => 'array',
        'mcp_cors_origins' => 'array',
        'observability_errors_dsn' => EncryptedSerialized::class,
        'observability_errors_enabled' => 'boolean',
        'observability_errors_sample_rate' => 'float',
        'observability_last_test_at' => 'datetime',
        'observability_tracing_auth_token' => EncryptedSerialized::class,
        'observability_tracing_enabled' => 'boolean',
        'observability_tracing_db_spans_enabled' => 'boolean',
        'observability_tracing_sample_rate' => 'float',
        'azure_tokens_alert_enabled' => 'boolean',
    ];

    /**
     * Tool names allowed through MCP, or null when the allow-list has never been set,
     * which allows every tool. Once System > MCP Server is saved the list is explicit, and
     * an empty one allows none -- the page shows each tool's switch, so "all off" has to
     * mean off. (It used to mean "all on", which the page displayed as all off.)
     *
     * @return list<string>|null
     */
    public function mcpAllowedTools(): ?array
    {
        $raw = $this->getAttributes()['mcp_allowed_tools'] ?? null;

        return $raw === null ? null : self::stringList($this->mcp_allowed_tools);
    }

    /**
     * @return list<string>
     */
    public function mcpCorsOrigins(): array
    {
        return self::stringList($this->mcp_cors_origins);
    }

    /**
     * Read a list column that may hold a double-encoded value.
     *
     * Both MCP list columns carry an `array` cast, but System > MCP Server used to
     * json_encode them before assigning, so a saved row holds a JSON *string* of the
     * list. The cast hands that back as a string, which broke tools/list (in_array on a
     * string) and the page's own mount. The page now writes arrays; rows it saved before
     * are read through here until they are next saved.
     *
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn (mixed $item): string => is_scalar($item) ? trim((string) $item) : '', $value),
            static fn (string $item): bool => $item !== '',
        ));
    }
}
