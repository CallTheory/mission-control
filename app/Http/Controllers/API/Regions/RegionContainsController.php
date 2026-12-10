<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\Regions;

use App\Http\Controllers\Controller;
use App\Models\GeoRegion;
use App\Models\System\Settings;
use App\Providers\JetstreamServiceProvider;
use App\Services\Geo\Exceptions\AddressNotFoundException;
use App\Services\Geo\Exceptions\GeocoderUnavailableException;
use App\Services\Geo\Exceptions\InvalidGeometryException;
use App\Services\Geo\RegionChecker;
use App\Support\RegionsSectionAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * GET|POST /api/regions/{slug}/contains?address=...&format=json|text
 *
 * Intelligent Series scripting reads a body only on a 200; on an error it sees the
 * status code alone. So every failure has its own status, and the codes ARE the
 * contract (docs/api/regions/contains.md):
 *
 *   200  answered: "1"/"0" (format=text) or JSON
 *   400  address missing, or an unknown format
 *   401  no token, or an invalid one (auth:sanctum)
 *   403  token lacks the regions:check permission, or the IP whitelist refused it
 *   404  no active region with that slug, or map regions are switched off
 *   422  address not found, or found less precisely than the region requires
 *   429  rate limited
 *   503  Geocodio not configured, switched off, rejected the key, or did not answer
 *
 * A token is always required, whatever System -> API Gateway says about tokens:
 * an open endpoint would let anyone spend the customer's Geocodio lookups.
 */
class RegionContainsController extends Controller
{
    public function __construct()
    {
        $settings = Settings::first();

        if ($settings && isset($settings->api_whitelist) && $settings->api_whitelist) {
            $this->middleware('api_whitelist');
        }
    }

    public function __invoke(Request $request, string $slug, RegionChecker $checker): Response|JsonResponse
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

        $region = GeoRegion::query()->active()->where('slug', $slug)->first();

        abort_if($region === null, 404);

        try {
            $result = $checker->check($region, $address);
        } catch (AddressNotFoundException) {
            abort(422);
        } catch (GeocoderUnavailableException $e) {
            Log::warning('Region check could not geocode: '.$e->getMessage(), ['region' => $region->slug]);
            abort(503);
        } catch (InvalidGeometryException $e) {
            // Saved boundaries are validated; this means the row was edited by hand.
            Log::error('Region has an unusable stored boundary: '.$e->getMessage(), ['region' => $region->slug]);
            abort(500);
        }

        if ($format === 'text') {
            return response($result->inside ? '1' : '0', 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        return response()->json($result->toArray());
    }
}
