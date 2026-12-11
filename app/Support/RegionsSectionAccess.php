<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\Capability;
use App\Models\Stats\Helpers;
use App\Models\User;

/**
 * Who may reach the Map Regions screens.
 *
 * Regions are installation-wide (like the WCTP gateway), so there is no team flag
 * or team scoping: only the system feature switch and the user's capability.
 * Controllers are the real page gate; the Livewire components repeat the check on
 * every request because Livewire does not re-run a controller's authorization on
 * POST /livewire/update.
 *
 * The API does not use this: scripts authenticate with a token carrying the
 * regions:check permission instead (see RegionContainsController).
 */
final class RegionsSectionAccess
{
    public const FEATURE = 'geo-regions';

    public static function enabled(): bool
    {
        return Helpers::isSystemFeatureEnabled(self::FEATURE);
    }

    /**
     * 404 when the feature is off, 403 without the capability. regions.manage
     * implies regions.view.
     */
    public static function authorize(Capability $capability): void
    {
        abort_unless(self::enabled(), 404);
        abort_unless(self::userAllows(auth()->user(), $capability), 403);
    }

    /**
     * For deciding which links and buttons to render.
     */
    public static function allows(Capability $capability): bool
    {
        return self::enabled() && self::userAllows(auth()->user(), $capability);
    }

    private static function userAllows(?User $user, Capability $capability): bool
    {
        if ($user === null) {
            return false;
        }

        if ($capability === Capability::RegionsView && $user->hasCapability(Capability::RegionsManage)) {
            return true;
        }

        return $user->hasCapability($capability);
    }
}
