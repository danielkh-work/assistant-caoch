<?php

namespace Tests\Feature;

use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Every administrative route is reachable by the administrator who actually
 * exists, and by nobody else.
 *
 * The regression this closes: the subscription screens, the pending-signup
 * approval endpoint and the RPP feature toggle were all gated on
 * role:super_admin. That role is created by SuperAdminRoleSeeder, so on an
 * environment where the seeder has not run it does not exist and Spatie's
 * role middleware refuses every caller - the platform administrator included.
 * The screens were simply unreachable.
 *
 * The gate that works is EnsureAdminPanelAccess ('admin.panel'), which calls
 * User::canAccessAdminPanel(): the super_admin role, OR an address listed in
 * config('admin_panel.emails'). The second arm is what a live install runs on.
 *
 * Existing coverage (SuperAdminSecurityTest, SubscriptionOverrideTest,
 * SubscriptionAdminWebTest, AdminAccessHardeningTest) already pins the
 * refusals for coaches and for the super_admin arm. This file adds the arm
 * none of them exercised - an allow-listed administrator holding no Spatie
 * role at all - plus the refusals the role gate used to provide.
 */
class AdminPanelAuthorizationTest extends TestCase
{
    use DatabaseTransactions;

    private const ADMIN_EMAIL = 'panel-admin@example.test';

    /**
     * The administrator a live install actually has: allow-listed address,
     * no Spatie role whatsoever.
     */
    private function allowListedAdmin(array $overrides = []): User
    {
        config(['admin_panel.emails' => self::ADMIN_EMAIL]);

        // User::booted() refuses to write an allow-listed address onto an
        // account that is not already super_admin - that guard is what stops
        // a coach forging their way onto the list. Creating the fixture is a
        // legitimate assignment, so it goes through the same escape hatch the
        // application's own provisioning uses.
        return User::withAdminEmailAssignment(function () use ($overrides) {
            return User::create(array_merge([
                'name' => 'Platform Admin',
                'email' => self::ADMIN_EMAIL,
                'password' => Hash::make('secret123'),
                'role' => 'head_coach',
                'status' => 'approved',
            ], $overrides));
        });
    }

    private function superAdmin(): User
    {
        $user = $this->coach();
        $user->assignRole('super_admin');

        return $user;
    }

    private function coach(array $overrides = []): User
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

    /** The account the wildcard-permission concern is about. */
    private function wildcardCoach(): User
    {
        $coach = $this->coach();
        $coach->givePermissionTo(Permission::findOrCreate('*', 'web'));

        return $coach->fresh();
    }

    // ── The fixture itself is what the test claims it is ─────────

    /** @test */
    public function the_allow_listed_admin_fixture_holds_no_administrative_role()
    {
        $admin = $this->allowListedAdmin();

        $this->assertFalse(
            $admin->hasRole('super_admin'),
            'The fixture must not hold super_admin, or it is not exercising the allow-list arm.'
        );

        // Creating any user syncs the users.role column onto a Spatie role,
        // so the real administrator carries head_coach like everyone else.
        // That is precisely why neither a role check on users.role nor a
        // permission check can identify an administrator here.
        $this->assertSame(['head_coach'], $admin->getRoleNames()->all());

        $this->assertTrue(
            $admin->canAccessAdminPanel(),
            'Panel access must come from the allow list alone.'
        );
    }

    /** @test */
    public function the_gate_holds_even_with_no_super_admin_role_in_the_database()
    {
        // Reproduces the staging condition exactly: the role does not exist
        // at all. Everything below has to keep working in that state.
        $role = \App\Models\Role::where('name', 'super_admin')->first();
        if ($role) {
            \Illuminate\Support\Facades\DB::table('model_has_roles')->where('role_id', $role->id)->delete();
            $role->delete();
            app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        }

        $this->assertFalse(\App\Models\Role::where('name', 'super_admin')->exists());

        $this->actingAs($this->allowListedAdmin())
            ->get('/admin/subscriptions')
            ->assertStatus(200);

        $this->actingAs($this->coach())
            ->get('/admin/subscriptions')
            ->assertStatus(403);
    }

    // ── Subscription web screens (5 routes) ──────────────────────

    /** @test */
    public function an_allow_listed_admin_can_open_every_subscription_web_screen()
    {
        $admin = $this->allowListedAdmin();
        $target = $this->coach();

        $this->actingAs($admin)->get('/admin/subscriptions')
            ->assertStatus(200)->assertSee('Subscription Management');

        $this->actingAs($admin)->get('/admin/subscriptions/settings')->assertStatus(200);

        $this->actingAs($admin)->get("/admin/subscriptions/{$target->id}")->assertStatus(200);
    }

    /** @test */
    public function an_allow_listed_admin_can_toggle_an_override_from_the_web_screen()
    {
        $admin = $this->allowListedAdmin();
        $target = $this->coach();

        $this->actingAs($admin)
            ->post("/admin/subscriptions/{$target->id}/override", [
                'enabled' => '1',
                'confirmed' => '1',
            ])
            ->assertRedirect();

        $this->assertTrue((bool) $target->fresh()->subscription_access_override);
        $this->assertSame($admin->id, (int) $target->fresh()->subscription_override_updated_by);
    }

    /** @test */
    public function a_coach_cannot_open_or_post_to_any_subscription_web_screen()
    {
        $coach = $this->coach();
        $target = $this->coach();

        $this->actingAs($coach)->get('/admin/subscriptions')->assertStatus(403);
        $this->actingAs($coach)->get('/admin/subscriptions/settings')->assertStatus(403);
        $this->actingAs($coach)->get("/admin/subscriptions/{$target->id}")->assertStatus(403);
        $this->actingAs($coach)->put('/admin/subscriptions/settings', [
            'subscription_grace_period_days' => 99,
            'confirmed' => '1',
        ])->assertStatus(403);
        $this->actingAs($coach)->post("/admin/subscriptions/{$target->id}/override", [
            'enabled' => '1',
            'confirmed' => '1',
        ])->assertStatus(403);

        $this->assertFalse((bool) $target->fresh()->subscription_access_override);
    }

    /** @test */
    public function a_wildcard_permission_holder_still_cannot_open_the_subscription_web_screens()
    {
        $this->actingAs($this->wildcardCoach())
            ->get('/admin/subscriptions')
            ->assertStatus(403);
    }

    // ── Subscription API routes (4 routes) ───────────────────────

    /** @test */
    public function an_allow_listed_admin_can_use_every_subscription_api_route()
    {
        $admin = $this->allowListedAdmin();
        $target = $this->coach();

        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/subscriptions/head-coaches')->assertStatus(200);
        $this->getJson('/api/admin/subscriptions/settings')->assertStatus(200);

        $this->patchJson("/api/admin/subscriptions/head-coaches/{$target->id}/override", ['enabled' => true])
            ->assertStatus(200)
            ->assertJsonFragment(['subscription_access_override' => true]);

        $this->putJson('/api/admin/subscriptions/settings', ['subscription_grace_period_days' => 7])
            ->assertStatus(200);

        $this->assertSame(7, SystemSetting::getInt('subscription_grace_period_days', 0));
    }

    /** @test */
    public function a_coach_cannot_use_any_subscription_api_route()
    {
        $coach = $this->coach();
        Sanctum::actingAs($coach);

        $this->getJson('/api/admin/subscriptions/head-coaches')->assertStatus(403);
        $this->getJson('/api/admin/subscriptions/settings')->assertStatus(403);
        $this->patchJson("/api/admin/subscriptions/head-coaches/{$coach->id}/override", ['enabled' => true])
            ->assertStatus(403);
        $this->putJson('/api/admin/subscriptions/settings', ['subscription_grace_period_days' => 99])
            ->assertStatus(403);

        $this->assertFalse((bool) $coach->fresh()->subscription_access_override);
    }

    /** @test */
    public function a_wildcard_permission_holder_cannot_use_the_subscription_api_routes()
    {
        $coach = $this->wildcardCoach();
        Sanctum::actingAs($coach);

        $this->patchJson("/api/admin/subscriptions/head-coaches/{$coach->id}/override", ['enabled' => true])
            ->assertStatus(403);

        $this->assertFalse((bool) $coach->fresh()->subscription_access_override);
    }

    /** @test */
    public function an_inactive_administrator_cannot_use_the_subscription_api_routes()
    {
        $admin = $this->allowListedAdmin(['status' => 'inactive']);
        Sanctum::actingAs($admin);

        // ensure.active runs before admin.panel and answers 401, not 403.
        $this->getJson('/api/admin/subscriptions/settings')->assertStatus(401);
    }

    /** @test */
    public function an_unapproved_administrator_cannot_use_the_subscription_api_routes()
    {
        $admin = $this->allowListedAdmin(['status' => 'pending']);
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/subscriptions/settings')->assertStatus(401);
    }

    /** @test */
    public function an_anonymous_caller_cannot_use_the_subscription_api_routes()
    {
        $this->getJson('/api/admin/subscriptions/settings')->assertStatus(401);
        $this->putJson('/api/admin/subscriptions/settings', ['subscription_grace_period_days' => 99])
            ->assertStatus(401);
    }

    // ── Pending-signup approval ──────────────────────────────────

    /** @test */
    public function an_allow_listed_admin_can_reach_the_approval_endpoint()
    {
        Sanctum::actingAs($this->allowListedAdmin());

        // 404 for a pending user that does not exist - past authorization,
        // which is the point. Anything but 403.
        $this->getJson('/api/approve-user/999999')->assertStatus(404);
    }

    /** @test */
    public function a_coach_cannot_reach_the_approval_endpoint()
    {
        Sanctum::actingAs($this->coach());

        $this->getJson('/api/approve-user/999999')->assertStatus(403);
    }

    /** @test */
    public function a_wildcard_permission_holder_cannot_reach_the_approval_endpoint()
    {
        Sanctum::actingAs($this->wildcardCoach());

        $this->getJson('/api/approve-user/999999')->assertStatus(403);
    }

    /** @test */
    public function an_inactive_administrator_cannot_reach_the_approval_endpoint()
    {
        // This route carried no ensure.active before. A suspended
        // administrator could still approve a signup and fire its
        // verification email.
        Sanctum::actingAs($this->allowListedAdmin(['status' => 'inactive']));

        $this->getJson('/api/approve-user/999999')->assertStatus(401);
    }

    /** @test */
    public function an_anonymous_caller_cannot_reach_the_approval_endpoint()
    {
        $this->getJson('/api/approve-user/999999')->assertStatus(401);
    }

    // ── The super_admin arm is not broken by any of this ─────────

    /** @test */
    public function a_super_admin_still_has_full_administrative_access()
    {
        $admin = $this->superAdmin();
        $target = $this->coach();

        $this->actingAs($admin)->get('/admin/subscriptions')->assertStatus(200);

        Sanctum::actingAs($admin);
        $this->getJson('/api/admin/subscriptions/settings')->assertStatus(200);
        $this->patchJson("/api/admin/subscriptions/head-coaches/{$target->id}/override", ['enabled' => true])
            ->assertStatus(200);
        $this->getJson('/api/approve-user/999999')->assertStatus(404);
    }

    // ── Navigation ───────────────────────────────────────────────

    /** @test */
    public function the_sidebar_shows_both_admin_items_to_an_allow_listed_admin()
    {
        $this->actingAs($this->allowListedAdmin())
            ->get('/admin/subscriptions')
            ->assertStatus(200)
            ->assertSee('Subscription Management', false)
            ->assertSee('Feature Settings', false);
    }
}
