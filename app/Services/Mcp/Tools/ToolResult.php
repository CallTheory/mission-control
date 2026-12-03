<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

/**
 * What a tool hands back: the `content` blocks of an MCP tools/call result.
 *
 * Failures a caller can act on ("no such call", "date range too wide") are results with
 * isError set, not JSON-RPC errors. The spec reserves protocol errors for a malformed
 * request or an unknown tool; a tool's own failure goes back as content so the model can
 * read it and try again.
 */
final class ToolResult
{
    /**
     * @param  array<int, array<string, mixed>>  $content
     */
    private function __construct(
        public readonly array $content,
        public readonly bool $isError = false,
    ) {}

    /**
     * Structured data, rendered as pretty JSON text -- the form every client can read.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function json(array $data): self
    {
        return self::text((string) json_encode(
            $data,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
        ));
    }

    public static function text(string $text): self
    {
        return new self([['type' => 'text', 'text' => $text]]);
    }

    /**
     * Audio alongside a short text description, since not every client renders audio.
     */
    public static function audio(string $base64, string $mimeType, string $description): self
    {
        return new self([
            ['type' => 'text', 'text' => $description],
            ['type' => 'audio', 'data' => $base64, 'mimeType' => $mimeType],
        ]);
    }

    public static function error(string $message): self
    {
        return new self([['type' => 'text', 'text' => $message]], true);
    }

    /**
     * @return array{content: array<int, array<string, mixed>>, isError: bool}
     */
    public function toArray(): array
    {
        return ['content' => $this->content, 'isError' => $this->isError];
    }
}
