<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Models\Stats\Calls\Call;
use App\Models\Stats\Calls\CallLog;
use App\Models\User;
use Illuminate\Support\Facades\Redis;

/**
 * The MCP tools' only door into Intelligent Series call data.
 *
 * Every Stats model runs its query against the switch database in its constructor, so a
 * tool that built them directly could not be tested without a live SQL Server. Tools go
 * through this class instead, and tests swap it in the container. It returns plain
 * arrays: rows leave here already decoupled from stdClass and the Stats models.
 *
 * Nothing here decides who may see what -- that is CallAccess, applied by the tools.
 * search() is the exception only in that it must push the scope into the query; it is
 * handed the scope rather than working it out.
 */
class CallRecords
{
    /**
     * The call's summary row, or null when the switch has no such call.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $isCallId): ?array
    {
        $details = (new Call(['ISCallId' => $isCallId]))->details();

        return $details === null ? null : self::row($details);
    }

    /**
     * Messages, message history, and the agent tracker timeline for one call.
     *
     * @return array{messages: array<int, array<string, mixed>>, history: array<int, array<string, mixed>>, tracker: array<int, array<string, mixed>>}
     */
    public function related(string $isCallId): array
    {
        $call = new Call(['ISCallId' => $isCallId]);

        return [
            'messages' => self::rows($call->messages()),
            'history' => self::rows($call->history()),
            'tracker' => self::rows($call->tracker()),
        ];
    }

    public function hasRecording(string $isCallId): bool
    {
        return (new Call(['ISCallId' => $isCallId]))->recordings() !== null;
    }

    /**
     * Whisper's output for a call, as written by WhisperCppTranscriptionJob, or null when
     * the call has not been transcribed (or the 24-hour cache entry has lapsed).
     *
     * @return array<int, array{from: mixed, to: mixed, text: string}>|null
     */
    public function transcript(string $isCallId): ?array
    {
        $raw = Redis::get("{$isCallId}.json");
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        if (! is_array($decoded) || ! isset($decoded['transcription']) || ! is_array($decoded['transcription'])) {
            return null;
        }

        $segments = [];

        foreach ($decoded['transcription'] as $line) {
            if (! is_array($line) || ! isset($line['text'])) {
                continue;
            }

            $segments[] = [
                'from' => $line['offsets']['from'] ?? null,
                'to' => $line['offsets']['to'] ?? null,
                'text' => trim((string) $line['text']),
            ];
        }

        return $segments === [] ? null : $segments;
    }

    /**
     * Run the call log query.
     *
     * @param  array{start: string, end: string, timezone: string, client_number?: ?string, ani?: ?string, agent?: ?int, min_duration?: ?int, max_duration?: ?int, keyword?: ?string, keyword_search?: ?string, has_messages?: ?bool, has_recordings?: ?bool, oldest_first?: bool}  $criteria
     * @param  array{allowed_accounts: string, allowed_billing: string}  $scope
     * @return array<int, array<string, mixed>>
     */
    public function search(array $criteria, array $scope): array
    {
        $log = new CallLog(
            $criteria['start'],
            $criteria['end'],
            $criteria['timezone'],
            $criteria['client_number'] ?? null,
            $criteria['ani'] ?? null,
            null,
            $criteria['agent'] ?? null,
            $criteria['min_duration'] ?? null,
            $criteria['max_duration'] ?? null,
            $criteria['keyword'] ?? null,
            $criteria['keyword_search'] ?? null,
            'statCallStart.Stamp',
            ($criteria['oldest_first'] ?? false) ? 'asc' : 'desc',
            $criteria['has_messages'] ?? null,
            $criteria['has_recordings'] ?? null,
            null,
            false,
            $scope['allowed_accounts'],
            $scope['allowed_billing'],
        );

        return self::rows($log->results);
    }

    /**
     * The account scope a user's searches run under, or null when they may search nothing.
     *
     * Mirrors CallAccess: a shared team searches its account allow-lists (empty meaning
     * unrestricted, which hasDecidedAccountScope() guarantees someone chose), and a
     * personal team searches only the calls its user handled.
     *
     * @return array{allowed_accounts: string, allowed_billing: string, agent: ?int}|null
     */
    public static function searchScope(User $user): ?array
    {
        $team = $user->currentTeam;

        if ($team === null || ! $team->hasDecidedAccountScope()) {
            return null;
        }

        if ($team->personal_team === true) {
            if ($user->agtId === null) {
                return null;
            }

            return ['allowed_accounts' => '', 'allowed_billing' => '', 'agent' => (int) $user->agtId];
        }

        return [
            'allowed_accounts' => (string) ($team->allowed_accounts ?? ''),
            'allowed_billing' => (string) ($team->allowed_billing ?? ''),
            'agent' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function row(mixed $row): array
    {
        return (array) json_decode((string) json_encode($row, JSON_INVALID_UTF8_SUBSTITUTE), true);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function rows(mixed $rows): array
    {
        if (! is_array($rows)) {
            return [];
        }

        return array_values(array_map(self::row(...), $rows));
    }
}
