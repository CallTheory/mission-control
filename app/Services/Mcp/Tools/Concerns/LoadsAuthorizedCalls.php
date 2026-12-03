<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools\Concerns;

use App\Models\User;
use App\Services\Mcp\CallRecords;
use App\Services\Mcp\Tools\ToolException;
use App\Support\CallAccess;
use Throwable;

/**
 * Load one call by id, for a user, through the same CallAccess rule as the call pages.
 *
 * Every tool that takes a call id goes through here. The vCon tool this replaced took a
 * team id and never used it, so any MCP user could read any call: keeping the check in
 * one place is what stops the next tool repeating that.
 */
trait LoadsAuthorizedCalls
{
    /**
     * @return array{0: string, 1: array<string, mixed>} the normalised id and the call's summary row
     */
    protected function authorizedCall(CallRecords $records, mixed $isCallId, User $user): array
    {
        $id = trim(is_scalar($isCallId) ? (string) $isCallId : '');

        if ($id === '' || ! ctype_digit($id) || (int) $id < 1 || strlen($id) > 12) {
            throw new ToolException('isCallId must be a positive whole number, as shown in the call log.');
        }

        try {
            $call = $records->find($id);
        } catch (ToolException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);

            throw new ToolException('Unable to query call data right now.');
        }

        // One message for "no such call" and "not yours", so the tool cannot be used to
        // discover which call ids exist outside the caller's accounts.
        if ($call === null || ! CallAccess::allowsRecord($user, $call['ClientNumber'] ?? null, $call['BillingCode'] ?? null, $call['agtId'] ?? null)) {
            throw new ToolException("Call {$id} was not found, or is not in an account you can access.");
        }

        return [$id, $call];
    }
}
