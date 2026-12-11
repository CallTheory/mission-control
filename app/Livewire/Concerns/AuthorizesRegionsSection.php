<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Enums\Capability;
use App\Support\RegionsSectionAccess;

/**
 * Authorization for the Map Regions Livewire components.
 *
 * Checked in boot(), which runs on the first render AND on every later
 * POST /livewire/update: Livewire does not re-apply the controller's check to
 * those, so an action is reachable without the page that rendered it. Actions
 * that change data check regions.manage again themselves.
 *
 * @see RegionsSectionAccess for the rule itself
 */
trait AuthorizesRegionsSection
{
    abstract protected function regionsCapability(): Capability;

    public function bootAuthorizesRegionsSection(): void
    {
        RegionsSectionAccess::authorize($this->regionsCapability());
    }

    protected function authorizeRegionsManage(): void
    {
        RegionsSectionAccess::authorize(Capability::RegionsManage);
    }
}
