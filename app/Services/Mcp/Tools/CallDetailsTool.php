<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\User;
use App\Services\Mcp\CallRecords;
use App\Services\Mcp\Tools\Concerns\LoadsAuthorizedCalls;

class CallDetailsTool implements ToolInterface
{
    use LoadsAuthorizedCalls;

    public function __construct(private readonly CallRecords $records) {}

    public function getName(): string
    {
        return 'get_call_details';
    }

    public function getDescription(): string
    {
        return 'Get everything recorded about one call by its isCallId: account, caller, timing, '
            .'the messages taken on it, the message history (deliveries, edits), and the agent '
            .'timeline. Use search_calls first to find the isCallId. Also reports whether a '
            .'recording and transcript exist; fetch the transcript with get_call_transcript.';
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
        [$id, $call] = $this->authorizedCall($this->records, $arguments['isCallId'] ?? null, $user);

        $related = $this->records->related($id);

        return ToolResult::json([
            'isCallId' => $id,
            'call' => $call,
            'messages' => $related['messages'],
            'messageHistory' => $related['history'],
            'agentTimeline' => $related['tracker'],
            'hasRecording' => $this->records->hasRecording($id),
            'hasTranscript' => $this->records->transcript($id) !== null,
        ]);
    }
}
