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
 * GET|POST /api/regions/area/{slug}/contains?address=...&format=json|text
 *
 * Is the address inside this one region? Status codes: see AnswersRegionChecks.
 */
class RegionContainsController extends Controller
{
    use AnswersRegionChecks;

    public function __construct()
    {
        $this->applyWhitelist();
    }

    public function __invoke(Request $request, string $slug, RegionChecker $checker): Response|JsonResponse
    {
        [$address, $format] = $this->admit($request);

        $region = GeoRegion::query()->active()->where('slug', $slug)->first();

        abort_if($region === null, 404);

        return $this->answer(fn () => $checker->check($region, $address), $format, ['region' => $region->slug]);
    }
}
