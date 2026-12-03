<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\System\Settings;
use App\Models\User;
use App\Services\Mcp\CallRecords;
use Carbon\CarbonImmutable;
use Throwable;

class SearchCallsTool implements ToolInterface
{
    public const MAX_RANGE_DAYS = 31;

    public const DEFAULT_LIMIT = 25;

    public const MAX_LIMIT = 100;

    public function __construct(private readonly CallRecords $records) {}

    public function getName(): string
    {
        return 'search_calls';
    }

    public function getDescription(): string
    {
        return 'Search the call log for calls in a time window (at most '.self::MAX_RANGE_DAYS.' days), '
            .'newest first. Filter by account, caller number, agent, duration, whether a message '
            .'was taken or a recording exists, or text inside message fields. Times are in the '
            .'call center\'s timezone, which the result reports. Returns isCallIds to pass to '
            .'get_call_details and get_call_transcript.';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'start' => [
                    'type' => 'string',
                    'description' => 'Start of the window, e.g. "2026-12-01 08:00:00", in the call center timezone.',
                ],
                'end' => [
                    'type' => 'string',
                    'description' => 'End of the window, e.g. "2026-12-01 17:00:00". Defaults to now.',
                ],
                'clientNumber' => [
                    'type' => 'string',
                    'description' => 'Only calls for this account (client number).',
                ],
                'callerNumber' => [
                    'type' => 'string',
                    'description' => 'Only calls from this caller ANI, digits as the switch stores them.',
                ],
                'agentId' => [
                    'type' => 'integer',
                    'description' => 'Only calls an agent with this agent id worked on.',
                ],
                'minDurationSeconds' => ['type' => 'integer', 'minimum' => 0],
                'maxDurationSeconds' => ['type' => 'integer', 'minimum' => 1],
                'hasMessages' => [
                    'type' => 'boolean',
                    'description' => 'true: only calls where a message was taken; false: only calls without.',
                ],
                'hasRecordings' => [
                    'type' => 'boolean',
                    'description' => 'true: only recorded calls; false: only unrecorded calls.',
                ],
                'messageText' => [
                    'type' => 'string',
                    'description' => 'Only calls with a message containing this text in any field (or in messageField).',
                ],
                'messageField' => [
                    'type' => 'string',
                    'description' => 'Restrict messageText to the message field with this name.',
                ],
                'oldestFirst' => ['type' => 'boolean', 'default' => false],
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => self::MAX_LIMIT,
                    'default' => self::DEFAULT_LIMIT,
                ],
            ],
            'required' => ['start'],
            'additionalProperties' => false,
        ];
    }

    public function authorize(User $user): bool
    {
        return true;
    }

    public function execute(array $arguments, User $user): ToolResult
    {
        $scope = CallRecords::searchScope($user);

        if ($scope === null) {
            throw new ToolException('Your team has no call data it can search. Ask an administrator to set its allowed accounts.');
        }

        $timezone = Settings::first()?->switch_data_timezone ?: 'UTC';
        $start = $this->parseTime($arguments['start'] ?? null, 'start', $timezone);
        $end = isset($arguments['end']) && $arguments['end'] !== ''
            ? $this->parseTime($arguments['end'], 'end', $timezone)
            : CarbonImmutable::now($timezone);

        if ($end->lessThanOrEqualTo($start)) {
            throw new ToolException('end must be after start.');
        }

        if ($start->diffInDays($end) > self::MAX_RANGE_DAYS) {
            throw new ToolException('The window can be at most '.self::MAX_RANGE_DAYS.' days. Narrow start and end.');
        }

        $limit = $this->intArg($arguments, 'limit') ?? self::DEFAULT_LIMIT;
        $limit = max(1, min(self::MAX_LIMIT, $limit));

        $criteria = [
            'start' => $start->format('Y-m-d H:i:s'),
            'end' => $end->format('Y-m-d H:i:s'),
            'timezone' => $timezone,
            'client_number' => $this->stringArg($arguments, 'clientNumber'),
            'ani' => $this->stringArg($arguments, 'callerNumber'),
            // A personal team is pinned to its own agent, whatever was asked for.
            'agent' => $scope['agent'] ?? $this->intArg($arguments, 'agentId'),
            'min_duration' => $this->intArg($arguments, 'minDurationSeconds'),
            'max_duration' => $this->intArg($arguments, 'maxDurationSeconds'),
            'keyword' => $this->stringArg($arguments, 'messageField'),
            'keyword_search' => $this->stringArg($arguments, 'messageText'),
            'has_messages' => $this->boolArg($arguments, 'hasMessages'),
            'has_recordings' => $this->boolArg($arguments, 'hasRecordings'),
            'oldest_first' => $this->boolArg($arguments, 'oldestFirst') ?? false,
        ];

        if ($criteria['keyword'] !== null && $criteria['keyword_search'] === null) {
            throw new ToolException('messageField needs messageText to search for.');
        }

        if ($criteria['client_number'] !== null && ! ctype_digit($criteria['client_number'])) {
            throw new ToolException('clientNumber must be digits only.');
        }

        try {
            $rows = $this->records->search($criteria, $scope);
        } catch (Throwable $e) {
            report($e);

            throw new ToolException('Unable to query call data right now.');
        }

        return ToolResult::json([
            'timezone' => $timezone,
            'start' => $criteria['start'],
            'end' => $criteria['end'],
            'totalMatches' => count($rows),
            'returned' => min($limit, count($rows)),
            'truncated' => count($rows) > $limit,
            'calls' => array_map(self::summarise(...), array_slice($rows, 0, $limit)),
        ]);
    }

    /**
     * The columns worth a model's attention, under names that say what they are.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function summarise(array $row): array
    {
        return [
            'isCallId' => isset($row['CallId']) ? (string) $row['CallId'] : null,
            'callStart' => $row['CallStart'] ?? null,
            'callEnd' => $row['CallEnd'] ?? null,
            'durationSeconds' => isset($row['CallDuration']) ? (int) $row['CallDuration'] : null,
            'clientNumber' => $row['ClientNumber'] ?? null,
            'clientName' => $row['ClientName'] ?? null,
            'billingCode' => $row['BillingCode'] ?? null,
            'callerNumber' => $row['CallerANI'] ?? null,
            'callerName' => $row['CallerName'] ?? null,
            'dialedNumber' => $row['CallerDNIS'] ?? null,
            'kind' => $row['Kind'] ?? null,
            'skill' => $row['SkillName'] ?? null,
            'agents' => $row['AgentNames'] ?? null,
            'callNote' => $row['CallNote'] ?? null,
            'hasMessages' => (bool) ($row['hasMessages'] ?? false),
            'hasRecording' => (bool) ($row['hasRecordings'] ?? false),
            'hasVideo' => (bool) ($row['hasVideo'] ?? false),
        ];
    }

    private function parseTime(mixed $value, string $name, string $timezone): CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            throw new ToolException("{$name} is required, e.g. \"2026-12-01 08:00:00\".");
        }

        try {
            return CarbonImmutable::parse($value, $timezone)->setTimezone($timezone);
        } catch (Throwable) {
            throw new ToolException("{$name} is not a date and time I can read: \"{$value}\".");
        }
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function stringArg(array $arguments, string $name): ?string
    {
        $value = $arguments[$name] ?? null;

        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, 200);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function intArg(array $arguments, string $name): ?int
    {
        $value = $arguments[$name] ?? null;

        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value)) {
            throw new ToolException("{$name} must be a whole number.");
        }

        return (int) $value;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function boolArg(array $arguments, string $name): ?bool
    {
        $value = $arguments[$name] ?? null;

        return $value === null ? null : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }
}
