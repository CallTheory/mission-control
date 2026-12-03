<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\User;

/**
 * One MCP tool. To add a tool: implement this, register it in
 * McpServer::TOOLS, and enable it under System > MCP Server if an allow-list is set.
 *
 * The caller has already passed the MCP utility gate by the time a tool runs. A tool
 * still owns its own data rules: call data goes through CallAccess (see
 * Concerns\LoadsAuthorizedCalls), and a tool that reads another utility's data checks
 * that utility's capability in authorize().
 */
interface ToolInterface
{
    /**
     * The tool name clients call it by. Changing it breaks saved allow-lists.
     */
    public function getName(): string;

    /**
     * What the tool does, written for the AI model choosing between tools.
     */
    public function getDescription(): string;

    /**
     * JSON Schema for the tool's arguments.
     *
     * @return array<string, mixed>
     */
    public function getInputSchema(): array;

    /**
     * Whether this user may see and call the tool at all. A tool that fails this is
     * left out of tools/list and treated as unknown by tools/call.
     */
    public function authorize(User $user): bool;

    /**
     * Run the tool. Throw ToolException for a failure the caller should read.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function execute(array $arguments, User $user): ToolResult;
}
