<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\Regions;

use App\Http\Controllers\API\Regions\Concerns\AnswersRegionChecks;
use App\Http\Controllers\Controller;
use App\Models\GeoRegion;
use App\Services\Geo\RegionChecker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * GET|POST /api/regions/client/{clientNumber}/contains?address=...&format=json|text
 *
 * Is the address inside ANY active region tagged with this Intelligent Series
 * client number? A client's service area can be several regions. 404 when no
 * active region carries the client number; other status codes: see
 * AnswersRegionChecks, and RegionChecker::checkAny() for when a 422 wins.
 */
class ClientRegionContainsController extends Controller
{
    use AnswersRegionChecks;

    public function __construct()
    {
        $this->applyWhitelist();
    }

    public function __invoke(Request $request, string $clientNumber, RegionChecker $checker): Response|JsonResponse
    {
        [$address, $format] = $this->admit($request);

        $regions = GeoRegion::activeForClient($clientNumber);

        abort_if($regions->isEmpty(), 404);

        return $this->answer(
            fn () => $checker->checkAny($regions, $address, $clientNumber),
            $format,
            ['client' => $clientNumber],
        );
    }
}
