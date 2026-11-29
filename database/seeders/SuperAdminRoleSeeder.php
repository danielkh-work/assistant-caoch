<?php

namespace Database\Seeders;

use App\Models\Role;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;

/**
 * A platform-level "super_admin" role, distinct from the user_type family
 * (head_coach/assistant_coach/qb/performance_coach, UserTypeRolesSeeder) and
 * the feature_tier family (Classic/Pro/HD, RolesAndPermissionsSeeder). No
 * such platform-admin concept existed anywhere in this codebase before
 * Phase 4 (audited, confirmed absent) - this seeder only creates the role
 * and its two permissions; it does NOT assign the role to any user. See the
 * Phase 4 rollout report for how to grant it to a real account.
 */
class SuperAdminRoleSeeder extends Seeder
{
    public function run(): void
    {
        Permission::firstOrCreate(['name' => 'subscription.override.manage', 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => 'subscription.settings.manage', 'guard_name' => 'web']);

        $role = Role::firstOrCreate(
            ['name' => 'super_admin', 'guard_name' => 'web'],
            ['category' => Role::CATEGORY_PLATFORM_ADMIN]
        );

        $role->syncPermissions(['subscription.override.manage', 'subscription.settings.manage']);
    }
}
