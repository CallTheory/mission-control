<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Mcp\Tools;

use App\Jobs\ProcessCallRecording;
use App\Models\System\Settings;
use App\Services\Mcp\CallRecords;
use App\Services\Mcp\Tools\CallDetailsTool;
use App\Services\Mcp\Tools\CallRecordingTool;
use App\Services\Mcp\Tools\CallTranscriptTool;
use App\Services\Mcp\Tools\ToolException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Mockery\MockInterface;

/**
 * The single-call tools: details, transcript, recording. What they share, and what the
 * vCon tool they replace got wrong, is the access check -- so most of this is about who
 * reaches which call.
 */
class CallToolsTest extends McpToolTestCase
{
    private function records(?array $call): CallRecords&MockInterface
    {
        return $this->mock(CallRecords::class, function (MockInterface $mock) use ($call): void {
            $mock->shouldReceive('find')->andReturn($call);
        });
    }

    public function test_details_returns_the_call_and_its_related_rows(): void
    {
        $records = $this->records($this->callRow());
        $records->shouldReceive('related')->with('42')->andReturn([
            'messages' => [['msgId' => 1, 'Summary' => 'Call back']],
            'history' => [],
            'tracker' => [['agtId' => 7]],
        ]);
        $records->shouldReceive('hasRecording')->andReturn(true);
        $records->shouldReceive('transcript')->andReturn(null);

        $data = $this->resultData(app(CallDetailsTool::class)->execute(['isCallId' => '42'], $this->sharedTeamUser('100')));

        $this->assertSame('42', $data['isCallId']);
        $this->assertSame('Call back', $data['messages'][0]['Summary']);
        $this->assertTrue($data['hasRecording']);
        $this->assertFalse($data['hasTranscript']);
    }

    public function test_a_call_outside_the_teams_accounts_reads_as_not_found(): void
    {
        $this->records($this->callRow(client: '999'));

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('was not found, or is not in an account you can access');

        app(CallDetailsTool::class)->execute(['isCallId' => '42'], $this->sharedTeamUser('100'));
    }

    public function test_a_missing_call_reads_the_same_as_a_forbidden_one(): void
    {
        $this->records(null);

        $this->expectExceptionMessage('was not found, or is not in an account you can access');

        app(CallDetailsTool::class)->execute(['isCallId' => '42'], $this->sharedTeamUser(unrestricted: true));
    }

    public function test_a_team_whose_scope_was_never_decided_reaches_no_call(): void
    {
        $this->records($this->callRow());

        $this->expectException(ToolException::class);

        app(CallDetailsTool::class)->execute(['isCallId' => '42'], $this->sharedTeamUser());
    }

    public function test_billing_scope_is_applied(): void
    {
        $records = $this->records($this->callRow(billing: 'B1'));
        $records->shouldReceive('related')->andReturn(['messages' => [], 'history' => [], 'tracker' => []]);
        $records->shouldReceive('hasRecording')->andReturn(false);
        $records->shouldReceive('transcript')->andReturn(null);

        $this->assertFalse(app(CallDetailsTool::class)->execute(['isCallId' => '42'], $this->sharedTeamUser(billing: 'B1'))->isError);

        $this->expectException(ToolException::class);
        app(CallDetailsTool::class)->execute(['isCallId' => '42'], $this->sharedTeamUser(billing: 'B2'));
    }

    public function test_a_non_numeric_call_id_is_rejected_before_any_query(): void
    {
        $records = $this->mock(CallRecords::class);
        $records->shouldNotReceive('find');

        $this->expectExceptionMessage('positive whole number');

        app(CallDetailsTool::class)->execute(['isCallId' => '1; drop table x'], $this->sharedTeamUser(unrestricted: true));
    }

    public function test_a_query_failure_is_reported_without_its_message(): void
    {
        $this->mock(CallRecords::class, function (MockInterface $mock): void {
            $mock->shouldReceive('find')->andThrow(new \RuntimeException('SQLSTATE connection refused to 10.0.0.5'));
        });

        try {
            app(CallDetailsTool::class)->execute(['isCallId' => '42'], $this->sharedTeamUser(unrestricted: true));
            $this->fail('Expected a ToolException.');
        } catch (ToolException $e) {
            $this->assertStringNotContainsString('10.0.0.5', $e->getMessage());
        }
    }

    public function test_transcript_returns_text_and_segments_when_present(): void
    {
        $records = $this->records($this->callRow());
        $records->shouldReceive('transcript')->with('42')->andReturn([
            ['from' => 0, 'to' => 1500, 'text' => 'Thank you for calling.'],
            ['from' => 1500, 'to' => 3000, 'text' => 'How can I help?'],
        ]);

        $data = $this->resultData(app(CallTranscriptTool::class)->execute(['isCallId' => '42'], $this->sharedTeamUser('100')));

        $this->assertSame('complete', $data['status']);
        $this->assertSame('Thank you for calling. How can I help?', $data['text']);
        $this->assertCount(2, $data['segments']);
    }

    public function test_transcript_starts_processing_when_missing(): void
    {
        Queue::fake();
        $records = $this->records($this->callRow());
        $records->shouldReceive('transcript')->andReturn(null);
        $records->shouldReceive('hasRecording')->andReturn(true);

        $data = $this->resultData(app(CallTranscriptTool::class)->execute(['isCallId' => '42'], $this->sharedTeamUser('100')));

        $this->assertSame('processing', $data['status']);
        Queue::assertPushed(ProcessCallRecording::class);
    }

    public function test_transcript_of_an_unrecorded_call_is_an_error(): void
    {
        Queue::fake();
        $records = $this->records($this->callRow());
        $records->shouldReceive('transcript')->andReturn(null);
        $records->shouldReceive('hasRecording')->andReturn(false);

        try {
            app(CallTranscriptTool::class)->execute(['isCallId' => '42'], $this->sharedTeamUser('100'));
            $this->fail('Expected a ToolException.');
        } catch (ToolException $e) {
            $this->assertStringContainsString('has no recording', $e->getMessage());
        }

        Queue::assertNothingPushed();
    }

    public function test_transcript_access_is_checked_before_dispatching_work(): void
    {
        Queue::fake();
        $this->records($this->callRow(client: '999'));

        try {
            app(CallTranscriptTool::class)->execute(['isCallId' => '42'], $this->sharedTeamUser('100'));
        } catch (ToolException) {
        }

        Queue::assertNothingPushed();
    }

    public function test_recording_returns_mp3_audio_content(): void
    {
        Settings::create(['mcp_max_response_size' => 1048576]);
        $this->records($this->callRow());
        Redis::shouldReceive('get')->with('42.mp3')->andReturn('mp3-bytes');

        $result = app(CallRecordingTool::class)->execute(['isCallId' => '42'], $this->sharedTeamUser('100'));

        $this->assertFalse($result->isError);
        $this->assertSame('audio', $result->content[1]['type']);
        $this->assertSame('audio/mpeg', $result->content[1]['mimeType']);
        $this->assertSame(base64_encode('mp3-bytes'), $result->content[1]['data']);
    }

    public function test_recording_converts_when_not_cached(): void
    {
        Settings::create(['mcp_max_response_size' => 1048576]);
        $this->records($this->callRow());
        Redis::shouldReceive('get')->with('42.mp3')->twice()->andReturn(null, 'converted');
        Artisan::shouldReceive('call')->once()->with('recording:convert-mp3', ['isCallID' => '42'])->andReturn(0);

        $result = app(CallRecordingTool::class)->execute(['isCallId' => '42'], $this->sharedTeamUser('100'));

        $this->assertSame(base64_encode('converted'), $result->content[1]['data']);
    }

    public function test_recording_too_large_for_the_response_limit_points_at_the_transcript(): void
    {
        Settings::create(['mcp_max_response_size' => 8192]);
        $this->records($this->callRow());
        Redis::shouldReceive('get')->with('42.mp3')->andReturn(str_repeat('x', 10000));

        $this->expectExceptionMessage('get_call_transcript');

        app(CallRecordingTool::class)->execute(['isCallId' => '42'], $this->sharedTeamUser('100'));
    }

    public function test_recording_access_used_to_skip_the_undecided_scope_rule(): void
    {
        // The old tool checked allowed lists directly, and empty lists read as "allow
        // all" -- so a team nobody had configured reached every recording.
        $this->records($this->callRow());
        Redis::shouldReceive('get')->never();

        $this->expectException(ToolException::class);

        app(CallRecordingTool::class)->execute(['isCallId' => '42'], $this->sharedTeamUser());
    }
}
