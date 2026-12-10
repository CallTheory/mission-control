<?php

declare(strict_types=1);

namespace App\Http\Controllers\System\Regions;

use App\Enums\Capability;
use App\Http\Controllers\Controller;
use App\Models\GeoRegion;
use App\Support\RegionsSectionAccess;
use Illuminate\View\View;

/**
 * The page gate for creating and editing a region. The Livewire editor inside
 * repeats the check on every request (AuthorizesRegionsSection).
 */
class RegionEditorController extends Controller
{
    public function create(): View
    {
        RegionsSectionAccess::authorize(Capability::RegionsManage);

        return view('system.regions.editor', ['region' => null]);
    }

    public function edit(GeoRegion $region): View
    {
        RegionsSectionAccess::authorize(Capability::RegionsManage);

        return view('system.regions.editor', ['region' => $region]);
    }
}
