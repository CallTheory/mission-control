<?php

declare(strict_types=1);

namespace App\Services\Mcp\OAuth;

use RuntimeException;

/**
 * An OAuth error response (RFC 6749 5.2): a registered error code plus a description.
 */
class OAuthException extends RuntimeException
{
    public function __construct(public readonly string $error, string $description, public readonly int $status = 400)
    {
        parent::__construct($description);
    }
}
