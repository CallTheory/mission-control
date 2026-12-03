<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Jobs\ProcessCallRecording;
use App\Models\User;
use App\Services\Mcp\CallRecords;
use App\Services\Mcp\Tools\Concerns\LoadsAuthorizedCalls;

class CallTranscriptTool implements ToolInterface
{
    use LoadsAuthorizedCalls;

    public function __construct(private readonly CallRecords $records) {}

    public function getName(): string
    {
        return 'get_call_transcript';
    }

    public function getDescription(): string
    {
        return 'Get the speech-to-text transcript of a call recording by isCallId, as full text '
            .'plus timed segments. Transcripts are made on demand: if one does not exist yet this '
            .'starts it and returns status "processing" -- call again in a minute or two. '
            .'Prefer this over get_call_recording for understanding what was said.';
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
        [$id] = $this->authorizedCall($this->records, $arguments['isCallId'] ?? null, $user);

        $segments = $this->records->transcript($id);

        if ($segments !== null) {
            return ToolResult::json([
                'isCallId' => $id,
                'status' => 'complete',
                'text' => implode(' ', array_filter(array_column($segments, 'text'))),
                'segments' => $segments,
                'note' => 'Machine transcription of the recording; speakers are not labelled.',
            ]);
        }

        if (! $this->records->hasRecording($id)) {
            throw new ToolException("Call {$id} has no recording, so there is no transcript.");
        }

        // The same job the recording player starts: it converts the recording and queues
        // Whisper. It is unique per call, so asking repeatedly does not pile up work.
        ProcessCallRecording::dispatch($id);

        return ToolResult::json([
            'isCallId' => $id,
            'status' => 'processing',
            'message' => 'Transcription has been started. Call get_call_transcript again in a minute or two.',
        ]);
    }
}
