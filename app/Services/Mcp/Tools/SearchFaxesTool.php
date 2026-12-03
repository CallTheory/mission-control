<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Enums\Utility;
use App\Models\PendingFax;
use App\Models\Stats\Helpers;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Throwable;

class SearchFaxesTool implements ToolInterface
{
    public const DEFAULT_LIMIT = 25;

    public const MAX_LIMIT = 100;

    /**
     * Rows read before the per-account filter. The filter runs in PHP (see execute()), so
     * the query reads past the limit to leave room for rows the caller may not see.
     */
    private const SCAN_LIMIT = 1000;

    private const STATUSES = ['pending', 'success', 'failed'];

    public function getName(): string
    {
        return 'search_faxes';
    }

    public function getDescription(): string
    {
        return 'Search outbound cloud faxes sent from the Intelligent Series, newest first: '
            .'whether each was delivered, is still pending, or failed and why. Filter by '
            .'account, destination fax number, status, and submission date.';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'clientNumber' => ['type' => 'string', 'description' => 'Only faxes for this account.'],
                'faxNumber' => ['type' => 'string', 'description' => 'Only faxes to this number (digits, partial match).'],
                'status' => [
                    'type' => 'string',
                    'enum' => self::STATUSES,
                    'description' => 'pending: not yet confirmed; success: delivered; failed: gave up.',
                ],
                'since' => [
                    'type' => 'string',
                    'description' => 'Only faxes submitted on or after this date/time. Defaults to 7 days ago.',
                ],
                'until' => ['type' => 'string', 'description' => 'Only faxes submitted before this date/time.'],
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => self::MAX_LIMIT,
                    'default' => self::DEFAULT_LIMIT,
                ],
            ],
            'additionalProperties' => false,
        ];
    }

    /**
     * Fax data belongs to the Cloud Faxing utility, so it takes that utility's gate as
     * well as the MCP one -- reaching MCP must not be a way around it.
     */
    public function authorize(User $user): bool
    {
        return Gate::forUser($user)->allows(Utility::CloudFaxing->capability()->value);
    }

    public function execute(array $arguments, User $user): ToolResult
    {
        $team = $user->currentTeam;

        if ($team === null || $team->personal_team === true || ! $team->hasDecidedAccountScope()) {
            throw new ToolException('Your team has no fax data it can search. Ask an administrator to set its allowed accounts.');
        }

        $status = $arguments['status'] ?? null;

        if ($status !== null && ! in_array($status, self::STATUSES, true)) {
            throw new ToolException('status must be one of: '.implode(', ', self::STATUSES).'.');
        }

        $since = $this->time($arguments['since'] ?? null, 'since') ?? CarbonImmutable::now()->subDays(7);
        $until = $this->time($arguments['until'] ?? null, 'until');
        $limit = max(1, min(self::MAX_LIMIT, (int) ($arguments['limit'] ?? self::DEFAULT_LIMIT)));

        $query = PendingFax::query()
            ->where('created_at', '>=', $since)
            ->latest('id')
            ->limit(self::SCAN_LIMIT);

        if ($until !== null) {
            $query->where('created_at', '<', $until);
        }

        if ($status !== null) {
            $query->where('delivery_status', $status);
        }

        if (is_scalar($arguments['clientNumber'] ?? null) && trim((string) $arguments['clientNumber']) !== '') {
            $query->where('client_number', trim((string) $arguments['clientNumber']));
        }

        $digits = preg_replace('/\D+/', '', (string) (is_scalar($arguments['faxNumber'] ?? null) ? $arguments['faxNumber'] : ''));

        if ($digits !== '' && $digits !== null) {
            $query->where('phone', 'like', '%'.$digits.'%');
        }

        $accounts = (string) ($team->allowed_accounts ?? '');
        $billing = (string) ($team->allowed_billing ?? '');
        $unrestricted = $accounts === '' && $billing === '';

        // A fax row carries its account number but not the billing code, so a team scoped
        // by billing code cannot be shown to own any fax: those rows fail closed. So do
        // faxes whose account could not be resolved, unless the team is unrestricted.
        $visible = $query->get()->filter(function (PendingFax $fax) use ($accounts, $billing, $unrestricted): bool {
            if ($unrestricted) {
                return true;
            }

            return filled($fax->client_number)
                && Helpers::allowedAccountAccess((string) $fax->client_number, '', $accounts, $billing);
        })->values();

        return ToolResult::json([
            'returned' => min($limit, $visible->count()),
            'truncated' => $visible->count() > $limit,
            'faxes' => $visible->take($limit)->map(fn (PendingFax $fax): array => [
                'id' => $fax->id,
                'clientNumber' => $fax->client_number,
                'clientName' => $fax->client_name,
                'faxNumber' => $fax->phone,
                'status' => $fax->delivery_status,
                'provider' => $fax->fax_provider,
                'queuedAt' => self::iso($fax->created_at),
                'submittedAt' => self::iso($fax->submitted_at),
                'resolvedAt' => self::iso($fax->resolved_at),
                'failureReason' => $fax->failure_reason,
                'failureStage' => $fax->failure_stage,
                'retried' => $fax->retried_at !== null,
            ])->all(),
        ]);
    }

    private static function iso(mixed $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value)->toIso8601String();
    }

    private function time(mixed $value, string $name): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value)) {
            throw new ToolException("{$name} must be a date or date and time.");
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            throw new ToolException("{$name} is not a date I can read: \"{$value}\".");
        }
    }
}
