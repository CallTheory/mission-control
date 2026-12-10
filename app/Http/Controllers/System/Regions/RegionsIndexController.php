<?php

declare(strict_types=1);

namespace App\Http\Controllers\System\Regions;

use App\Enums\Capability;
use App\Http\Controllers\Controller;
use App\Support\RegionsSectionAccess;
use Illuminate\View\View;

class RegionsIndexController extends Controller
{
    public function __invoke(): View
    {
        RegionsSectionAccess::authorize(Capability::RegionsView);

        return view('system.regions.index');
    }
}
