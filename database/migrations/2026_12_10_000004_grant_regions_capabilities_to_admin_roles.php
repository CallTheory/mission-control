<?php

use App\Enums\Capability;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Existing installs: give the admin and technical system roles the map regions
 * capabilities. config/roles.php covers roles seeded after this deploy;
 * SeedDefaultRolesForTeam only syncs capabilities for roles it creates.
 */
return new class extends Migration
{
    private const CAPABILITIES = [
        Capability::RegionsManage,
        Capability::RegionsView,
    ];

    public function up(): void
    {
        $now = now();

        $roleIds = DB::table('roles')
            ->where('is_system', true)
            ->whereIn('key', ['admin', 'technical'])
            ->pluck('id');

        foreach ($roleIds as $roleId) {
            foreach (self::CAPABILITIES as $capability) {
                DB::table('role_capability')->insertOrIgnore([
                    'role_id' => $roleId,
                    'capability' => $capability->value,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('role_capability')
            ->whereIn('capability', array_map(fn (Capability $c): string => $c->value, self::CAPABILITIES))
            ->delete();

        DB::table('suffix_rules')
            ->whereIn('capability', array_map(fn (Capability $c): string => $c->value, self::CAPABILITIES))
            ->delete();
    }
};
