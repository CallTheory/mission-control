<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use RuntimeException;

/**
 * A tool failure whose message is written for the caller and safe to show them.
 *
 * McpServer returns these messages verbatim as an isError result. Any other exception is
 * logged and replaced with a generic message, so a stray SQL error or file path never
 * reaches a third-party AI client.
 */
class ToolException extends RuntimeException {}
