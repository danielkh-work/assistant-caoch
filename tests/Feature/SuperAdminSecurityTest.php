<?php

namespace Tests\Feature;

use App\Models\SystemSetting;
use App\Models\User;
use App\Models\WordPressSubscription;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Phase 5 section 3: verifies the specific escalation paths the spec asked
 * about, rather than re-asserting what SubscriptionOverrideTest already
 * covers. See each test's comment for which concern it closes.
 */
class SuperAdminSecurityTest extends TestCase
{
    use DatabaseTransactions;

    private function headCoach(array $overrides = []): User
    {
        $user = User::create(array_merge([
            'name' => 'Head Coach',
            'email' => 'hc-'.uniqid().'@example.com',
            'password' => Hash::make('secret123'),
            'role' => 'head_coach',
            'status' => 'approved',
        ], $overrides));
        $user->assignRole('head_coach');

        return $user;
    }

    private function superAdmin(): User
    {
        $user = $this->headCoach();
        $user->assignRole('super_admin');

        return $user;
    }

    /** @test */
    public function a_head_coach_cannot_enable_their_own_subscription_override()
    {
        $headCoach = $this->headCoach();

        $this->actingAs($headCoach, 'sanctum')
            ->patchJson("/api/admin/subscriptions/head-coaches/{$headCoach->id}/override", ['enabled' => true])
            ->assertStatus(403);

        $this->assertFalse((bool) $headCoach->fresh()->subscription_access_override);
    }

    /** @test */
    public function an_unauthorized_user_cannot_modify_subscription_settings()
    {
        $headCoach = $this->headCoach();

        $this->actingAs($headCoach, 'sanctum')
            ->putJson('/api/admin/subscriptions/settings', ['subscription_grace_period_days' => 99])
            ->assertStatus(403);

        $this->assertEquals(0, SystemSetting::getInt('subscription_grace_period_days', 0));
    }

    /**
     * Directly simulates what the existing per-user permission screen
     * (UserPermissionController::update(), gated by role_permission.manage,
     * which head_coach already holds via the '*' wildcard) could grant: a
     * direct permission grant on the subscription permissions a head_coach
     * could reach without ever becoming a 'super_admin' Spatie role. Proves
     * the admin routes' role:super_admin gate has no such escape hatch -
     * this is the same class of bug the wildcard already exposed once
     * (Phase 4), now closed structurally rather than by one permission name.
     */
    /** @test */
    public function granting_the_subscription_permissions_directly_still_does_not_satisfy_the_super_admin_role_gate()
    {
        $headCoach = $this->headCoach();
        $headCoach->syncPermissions(
            Permission::whereIn('name', ['subscription.override.manage', 'subscription.settings.manage'])->get()
        );

        $this->assertTrue($headCoach->fresh()->can('subscription.override.manage'));

        $this->actingAs($headCoach->fresh(), 'sanctum')
            ->patchJson("/api/admin/subscriptions/head-coaches/{$headCoach->id}/override", ['enabled' => true])
            ->assertStatus(403);
    }

    /**
     * RoleController (role_permission.manage - head_coach already holds it
     * via '*') only ever reads/writes Role::userType() rows - 'super_admin'
     * is seeded under Role::CATEGORY_PLATFORM_ADMIN, so it is out of that
     * controller's query scope entirely (edit/update/destroy all 404 on it).
     * This test proves that scoping holds, i.e. the existing role-management
     * endpoint cannot be used to edit or delete the super_admin role.
     */
    /** @test */
    public function the_existing_role_management_endpoint_cannot_reach_the_super_admin_role()
    {
        $headCoach = $this->headCoach();
        $headCoach->givePermissionTo(Permission::firstOrCreate(['name' => 'role_permission.manage', 'guard_name' => 'web']));

        $superAdminRole = \App\Models\Role::where('name', 'super_admin')->first();
        $this->assertNotNull($superAdminRole, 'SuperAdminRoleSeeder must have run');

        // Now refused a step earlier than it used to be: EnsureAdminPanelAccess
        // keeps coaching accounts out of the Blade panel entirely, so this
        // never reaches RoleController at all. 403 rather than the previous
        // 404 - a stronger refusal, for the same guarantee.
        $this->actingAs($headCoach, 'web')
            ->put("/roles/{$superAdminRole->id}", ['name' => 'hijacked', 'permissions' => ['*']])
            ->assertStatus(403);

        $this->assertSame('super_admin', $superAdminRole->fresh()->name);
    }

    /**
     * The controller-level scoping this test was originally written for,
     * exercised by somebody who IS allowed into the panel - otherwise the
     * new middleware would hide a regression in it.
     *
     * @test
     */
    public function role_management_still_cannot_reach_the_super_admin_role_even_for_an_admin()
    {
        $admin = \App\Models\User::factory()->admin()->create(['status' => 'approved']);
        $admin->givePermissionTo(Permission::firstOrCreate(['name' => 'role_permission.manage', 'guard_name' => 'web']));

        $superAdminRole = \App\Models\Role::where('name', 'super_admin')->first();

        $this->actingAs($admin, 'web')
            ->put("/roles/{$superAdminRole->id}", ['name' => 'hijacked', 'permissions' => ['*']])
            ->assertStatus(404);

        $this->assertSame('super_admin', $superAdminRole->fresh()->name);
    }

    /** @test */
    public function the_override_does_not_bypass_account_approval_suspension_or_authentication()
    {
        SystemSetting::setBool('subscription_enforcement_enabled', true, null);

        foreach (['rejected', 'inactive', 'pending'] as $status) {
            $user = $this->headCoach(['status' => $status, 'password' => Hash::make('secret123')]);
            $user->setSubscriptionOverride(true, 1);

            $this->postJson('/api/login', ['email' => $user->email, 'password' => 'secret123'])
                ->assertStatus(422, "override must not let a '{$status}' account log in");
        }
    }

    /** @test */
    public function a_suspended_head_coachs_override_does_not_grant_subordinate_access()
    {
        $headCoach = $this->headCoach(['status' => 'inactive']);
        $headCoach->setSubscriptionOverride(true, 1);

        $assistant = User::create([
            'name' => 'Assistant',
            'email' => 'assistant-'.uniqid().'@example.com',
            'password' => Hash::make('secret123'),
            'role' => 'assistant_coach',
            'status' => 'approved',
            'head_coach_id' => $headCoach->id,
        ]);

        $this->assertFalse(
            app(\App\Services\SubscriptionEligibilityService::class)->isEligible($assistant),
            'a suspended head coach must not be able to grant subordinate access through the override'
        );
    }

    /** @test */
    public function a_rejected_head_coachs_real_active_subscription_still_does_not_grant_subordinate_access()
    {
        // The same principle extended to a genuinely active subscription,
        // not just the override - a rejected Head Coach's team should not
        // keep working off a subscription that's still technically current.
        $headCoach = $this->headCoach(['status' => 'rejected']);
        WordPressSubscription::create([
            'user_id' => $headCoach->id,
            'external_customer_id' => 'cus_'.uniqid(),
            'external_subscription_id' => 'sub_'.uniqid(),
            'plan' => 'pro',
            'status' => 'active',
            'payment_status' => 'paid',
            'last_paid_through_at' => now()->addDays(10),
        ]);

        $assistant = User::create([
            'name' => 'Assistant',
            'email' => 'assistant-'.uniqid().'@example.com',
            'password' => Hash::make('secret123'),
            'role' => 'assistant_coach',
            'status' => 'approved',
            'head_coach_id' => $headCoach->id,
        ]);

        $this->assertFalse(app(\App\Services\SubscriptionEligibilityService::class)->isEligible($assistant));
    }

    /** @test */
    public function the_super_admin_role_is_outside_the_mass_assignable_role_name_space_used_at_registration()
    {
        // WordPressUserProvisioningService::createOrRejectConflict() hardcodes
        // 'head_coach' and never reads a role from the request - there is no
        // path from registration input to any role name, let alone
        // super_admin. This documents that invariant with a direct assertion
        // rather than re-deriving it from reading the service again.
        $reflection = new \ReflectionClass(\App\Services\WordPressUserProvisioningService::class);
        $source = file_get_contents($reflection->getFileName());

        $this->assertStringNotContainsString("\$identity['role']", $source);
        $this->assertStringContainsString("'role' => 'head_coach'", $source);
    }
}
