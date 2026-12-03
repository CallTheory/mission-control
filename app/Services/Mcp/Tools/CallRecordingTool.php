<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\System\Settings;
use App\Models\User;
use App\Services\Mcp\CallRecords;
use App\Services\Mcp\Tools\Concerns\LoadsAuthorizedCalls;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Redis;

class CallRecordingTool implements ToolInterface
{
    use LoadsAuthorizedCalls;

    /**
     * Headroom for the JSON-RPC envelope and the text block around the audio.
     */
    private const ENVELOPE_BYTES = 4096;

    public function __construct(private readonly CallRecords $records) {}

    public function getName(): string
    {
        return 'get_call_recording';
    }

    public function getDescription(): string
    {
        return 'Get a call recording as MP3 audio by isCallId. Large recordings exceed the '
            .'server\'s response size limit; to understand what was said, use '
            .'get_call_transcript instead. An unconverted recording can take up to 30 seconds.';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'isCallId' => [
                    'type' => 'string',
                    'description' => 'The Intelligent Series call id (CallId in search_calls results).',
                ],
            ],
            'required' => ['isCallId'],
            'additionalProperties' => false,
        ];
    }

    public function authorize(User $user): bool
    {
        return true;
    }

    public function execute(array $arguments, User $user): ToolResult
    {
        // Was a hand-rolled allowed-accounts check that skipped CallAccess's personal-team
        // and undecided-scope rules, so an unconfigured team reached every recording.
        [$id] = $this->authorizedCall($this->records, $arguments['isCallId'] ?? null, $user);

        [$mp3, $cached] = $this->mp3($id);

        $base64 = base64_encode($mp3);
        $limit = (int) (Settings::query()->value('mcp_max_response_size') ?? 1048576);

        if (strlen($base64) + self::ENVELOPE_BYTES > $limit) {
            throw new ToolException(sprintf(
                'The recording for call %s is %s as MP3, more than this server\'s %s response limit. '
                .'Use get_call_transcript to read what was said.',
                $id,
                self::megabytes(strlen($base64)),
                self::megabytes($limit),
            ));
        }

        return ToolResult::audio($base64, 'audio/mpeg', sprintf(
            'MP3 recording of call %s (%d bytes%s).',
            $id,
            strlen($mp3),
            $cached ? '' : ', freshly converted',
        ));
    }

    /**
     * @return array{0: string, 1: bool} the MP3 bytes, and whether they were already cached
     */
    private function mp3(string $isCallId): array
    {
        $cacheKey = "{$isCallId}.mp3";
        $mp3 = Redis::get($cacheKey);

        if (is_string($mp3) && $mp3 !== '') {
            return [$mp3, true];
        }

        if (Artisan::call('recording:convert-mp3', ['isCallID' => $isCallId]) !== 0) {
            throw new ToolException("Call {$isCallId} has no recording, or it could not be converted.");
        }

        $mp3 = Redis::get($cacheKey);

        if (! is_string($mp3) || $mp3 === '') {
            throw new ToolException("The recording for call {$isCallId} was converted but could not be read back. Try again.");
        }

        return [$mp3, false];
    }

    private static function megabytes(int $bytes): string
    {
        return number_format($bytes / 1048576, 1).' MB';
    }
}
