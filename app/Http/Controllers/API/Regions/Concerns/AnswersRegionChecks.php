<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\Regions\Concerns;

use App\Models\System\Settings;
use App\Providers\JetstreamServiceProvider;
use App\Services\Geo\ClientRegionCheckResult;
use App\Services\Geo\Exceptions\AddressNotFoundException;
use App\Services\Geo\Exceptions\GeocoderUnavailableException;
use App\Services\Geo\Exceptions\InvalidGeometryException;
use App\Services\Geo\RegionCheckResult;
use App\Support\RegionsSectionAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * What both region check endpoints share: the token rule, the request
 * parameters, and the mapping from failures to status codes. The codes ARE the
 * contract (docs/api/regions/contains.md), because Intelligent Series scripting
 * reads a body only on a 200:
 *
 *   200  answered: "1"/"0" (format=text) or JSON
 *   400  address missing, or an unknown format
 *   401  no token, or an invalid one (auth:sanctum)
 *   403  token lacks the regions:check permission, or the IP whitelist refused it
 *   404  no active region by that name / for that client, or map regions are off
 *   422  address not found, or found less precisely than a region requires
 *   429  rate limited
 *   503  no Geocodio key stored, Geocodio rejected the key, or did not answer
 *
 * A token is always required, whatever System -> API Gateway says about tokens:
 * an open endpoint would let anyone spend the customer's Geocodio lookups.
 */
trait AnswersRegionChecks
{
    protected function applyWhitelist(): void
    {
        $settings = Settings::first();

        if ($settings && isset($settings->api_whitelist) && $settings->api_whitelist) {
            $this->middleware('api_whitelist');
        }
    }

    /**
     * Aborts with 404/403/400 as the contract says; returns the address and format.
     *
     * @return array{string, 'json'|'text'}
     */
    protected function admit(Request $request): array
    {
        abort_unless(RegionsSectionAccess::enabled(), 404);

        // Only a real API token carrying the permission by name. A browser session
        // (TransientToken) or a blanket '*' token would pass tokenCan(); neither was
        // granted this on purpose.
        $token = $request->user()?->currentAccessToken();
        abort_unless(
            $token instanceof PersonalAccessToken
                && in_array(JetstreamServiceProvider::REGIONS_CHECK_PERMISSION, (array) $token->abilities, true),
            403
        );

        $address = $request->input('address');
        $address = is_string($address) ? trim($address) : '';
        $format = $request->input('format', 'json');

        abort_if($address === '' || mb_strlen($address) > 500, 400, 'An address is required.');
        abort_unless(in_array($format, ['json', 'text'], true), 400, 'format must be json or text.');

        return [$address, $format];
    }

    /**
     * Runs the check and turns its result or failure into the response.
     *
     * @param  callable(): (RegionCheckResult|ClientRegionCheckResult)  $check
     * @param  array<string, mixed>  $logContext
     */
    protected function answer(callable $check, string $format, array $logContext): Response|JsonResponse
    {
        try {
            $result = $check();
        } catch (AddressNotFoundException) {
            abort(422);
        } catch (GeocoderUnavailableException $e) {
            Log::warning('Region check could not geocode: '.$e->getMessage(), $logContext);
            abort(503);
        } catch (InvalidGeometryException $e) {
            // Saved boundaries are validated; this means a row was edited by hand.
            Log::error('Region has an unusable stored boundary: '.$e->getMessage(), $logContext);
            abort(500);
        }

        $inside = $result instanceof ClientRegionCheckResult ? $result->inside() : $result->inside;

        if ($format === 'text') {
            return response($inside ? '1' : '0', 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        return response()->json($result->toArray());
    }
}
