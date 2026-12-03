<?php

declare(strict_types=1);

namespace App\Services\Mcp\Protocol;

class JsonRpcMessage
{
    public const VERSION = '2.0';

    public function __construct(
        public readonly string $jsonrpc = self::VERSION,
        public readonly ?string $method = null,
        public readonly mixed $params = null,
        public readonly mixed $result = null,
        public readonly ?array $error = null,
        public readonly string|int|null $id = null
    ) {}

    /**
     * Create a request message
     */
    public static function request(string $method, mixed $params = null, string|int|null $id = null): self
    {
        return new self(
            method: $method,
            params: $params,
            id: $id
        );
    }

    /**
     * Create a notification message (request without id)
     */
    public static function notification(string $method, mixed $params = null): self
    {
        return new self(
            method: $method,
            params: $params
        );
    }

    /**
     * Create a success response
     */
    public static function success(mixed $result, string|int|null $id = null): self
    {
        return new self(
            result: $result,
            id: $id
        );
    }

    /**
     * Create an error response
     */
    public static function error(int $code, string $message, mixed $data = null, string|int|null $id = null): self
    {
        $error = [
            'code' => $code,
            'message' => $message,
        ];

        if ($data !== null) {
            $error['data'] = $data;
        }

        return new self(
            error: $error,
            id: $id
        );
    }

    /**
     * Parse a single JSON-RPC message from a string.
     */
    public static function parse(string $json): ?self
    {
        $data = json_decode($json, true);

        return is_array($data) && ! array_is_list($data) ? self::fromArray($data) : null;
    }

    /**
     * Build a message from one decoded JSON object, or null when it is not valid JSON-RPC 2.0.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        if (($data['jsonrpc'] ?? null) !== self::VERSION) {
            return null;
        }

        $id = $data['id'] ?? null;

        if ($id !== null && ! is_string($id) && ! is_int($id)) {
            return null;
        }

        if (isset($data['method']) && ! is_string($data['method'])) {
            return null;
        }

        return new self(
            jsonrpc: $data['jsonrpc'],
            method: $data['method'] ?? null,
            params: $data['params'] ?? null,
            result: $data['result'] ?? null,
            error: is_array($data['error'] ?? null) ? $data['error'] : null,
            id: $id
        );
    }

    /**
     * Convert to JSON string
     */
    public function toJson(): string
    {
        return (string) json_encode($this->toArray(), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = ['jsonrpc' => $this->jsonrpc];

        if ($this->method !== null) {
            $data['method'] = $this->method;
        }

        if ($this->params !== null) {
            $data['params'] = $this->params;
        }

        if ($this->result !== null) {
            $data['result'] = $this->result;
        }

        if ($this->error !== null) {
            $data['error'] = $this->error;
        }

        // A response always carries its id -- null when the request's id could not be
        // read (a parse error). Only a notification goes without one.
        if ($this->id !== null || $this->method === null) {
            $data['id'] = $this->id;
        }

        return $data;
    }

    /**
     * Check if this is a request
     */
    public function isRequest(): bool
    {
        return $this->method !== null && $this->error === null && $this->result === null;
    }

    /**
     * Check if this is a notification
     */
    public function isNotification(): bool
    {
        return $this->isRequest() && $this->id === null;
    }

    /**
     * Check if this is a response
     */
    public function isResponse(): bool
    {
        return ! $this->isRequest();
    }
}
