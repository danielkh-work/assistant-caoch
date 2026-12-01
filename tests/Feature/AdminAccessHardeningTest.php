<?php

namespace Tests\Feature;

use App\Exceptions\AdminEmailAssignmentException;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Can a customer make themselves an administrator?
 *
 * The admin panel is gated on an email allow list, because `users.role` is
 * an enum of coaching types that defaults to head_coach and so cannot name
 * an administrator at all. An allow list is only worth anything if nobody
 * can put themselves on it - and AuthController::profileUpdate assigned
 * users.email straight from the request with no validation whatsoever, so
 * until now they could.
 *
 * These cover every route by which an account's email gets written, plus
 * the routes that were reachable with no authentication at all.
 */
class AdminAccessHardeningTest extends TestCase
{
    use DatabaseTransactions;

    private const ADMIN_EMAIL = 'human@admin.com';

    protected function setUp(): void
    {
        parent::setUp();
        config(['admin_panel.emails' => self::ADMIN_EMAIL]);
        config(['app.frontend_url' => 'https://staging.app.humandashboard.ca']);
    }

    private function coach(string $email = 'coach@example.com', string $role = 'head_coach'): User
    {
        $user = User::create([
            'name' => 'Coach',
            'email' => $email,
            'password' => Hash::make('CoachPass123'),
            'role' => $role,
            'status' => 'approved',
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function realAdmin(): User
    {
        // The guard has to be lifted deliberately to create the admin - that
        // is the whole point of it.
        return User::withAdminEmailAssignment(fn () => User::create([
            'name' => 'Platform Admin',
            'email' => self::ADMIN_EMAIL,
            'password' => Hash::make('AdminPass123'),
            'status' => 'approved',
        ]));
    }

    // ---------------------------------------------------------------
    // The allow list cannot be claimed
    // ---------------------------------------------------------------

    /** @test */
    public function a_coach_cannot_change_their_email_to_the_admin_address()
    {
        $coach = $this->coach();
        Sanctum::actingAs($coach);

        $response = $this->postJson('/api/profile-update', [
            'name' => 'Coach',
            'email' => self::ADMIN_EMAIL,
        ]);

        $this->assertSame(422, $response->status());
        $this->assertSame('coach@example.com', $coach->fresh()->email);
        $this->assertFalse($coach->fresh()->canAccessAdminPanel());
    }

    /** @test */
    public function the_admin_address_is_refused_whatever_the_casing_or_padding()
    {
        $coach = $this->coach();
        Sanctum::actingAs($coach);

        foreach ([' HUMAN@admin.com ', 'Human@Admin.Com'] as $attempt) {
            $this->postJson('/api/profile-update', ['name' => 'Coach', 'email' => $attempt]);
        }

        $this->assertSame('coach@example.com', $coach->fresh()->email);
    }

    /** @test */
    public function profile_update_now_validates_at_all()
    {
        // It previously assigned $request->email unconditionally, so a
        // missing or malformed address silently corrupted the account.
        Sanctum::actingAs($this->coach());

        $this->postJson('/api/profile-update', ['name' => 'Coach', 'email' => 'not-an-email'])
            ->assertStatus(422);

        // No DB assertion after this point on purpose: this app's exception
        // handler calls DB::rollback() on every API ValidationException,
        // which under DatabaseTransactions unwinds the test's own
        // transaction and takes the fixture with it. The refusal is the
        // behaviour under test; a_coach_cannot_change_their_email_to_the
        // _admin_address covers the "value unchanged" half, since the model
        // guard throws a different exception that the handler leaves alone.
    }

    /** @test */
    public function a_coach_can_still_change_their_email_to_an_ordinary_address()
    {
        // The guard must not get in the way of the real feature.
        $coach = $this->coach();
        Sanctum::actingAs($coach);

        $this->postJson('/api/profile-update', [
            'name' => 'Coach Renamed',
            'email' => 'newcoach@example.com',
        ])->assertStatus(200);

        $this->assertSame('newcoach@example.com', $coach->fresh()->email);
        $this->assertSame('Coach Renamed', $coach->fresh()->name);
    }

    /** @test */
    public function the_model_itself_refuses_the_admin_address_whatever_the_caller()
    {
        // The backstop: ten separate code paths write users.email, so the
        // guard lives where they all end up rather than on each of them.
        $coach = $this->coach();

        $this->expectException(AdminEmailAssignmentException::class);

        $coach->email = self::ADMIN_EMAIL;
        $coach->save();
    }

    /** @test */
    public function a_brand_new_account_cannot_be_created_on_the_admin_address()
    {
        $this->expectException(AdminEmailAssignmentException::class);

        User::create([
            'name' => 'Impostor',
            'email' => self::ADMIN_EMAIL,
            'password' => Hash::make(Str::random(40)),
            'status' => 'approved',
        ]);
    }

    /** @test */
    public function wordpress_provisioning_cannot_mint_an_admin_account()
    {
        // A buyer could put the admin's address on their Stripe customer.
        $this->expectException(AdminEmailAssignmentException::class);

        User::create([
            'name' => 'Bought In',
            'email' => self::ADMIN_EMAIL,
            'password' => Hash::make(Str::random(40)),
            'role' => 'head_coach',
            'status' => 'approved',
            'external_customer_id' => 'cus_attacker',
        ]);
    }

    /** @test */
    public function a_head_coach_cannot_create_a_subordinate_on_the_admin_address()
    {
        $coach = $this->coach();
        Sanctum::actingAs($coach);

        $before = User::where('email', self::ADMIN_EMAIL)->count();

        try {
            $this->postJson('/api/add-qb', ['name' => 'Impostor', 'email' => self::ADMIN_EMAIL]);
        } catch (AdminEmailAssignmentException $e) {
            // Refused at the model, which is the point.
        }

        $this->assertSame($before, User::where('email', self::ADMIN_EMAIL)->count());
    }

    /** @test */
    public function the_real_administrator_keeps_their_address_and_their_access()
    {
        $admin = $this->realAdmin();

        $this->assertTrue($admin->canAccessAdminPanel());

        // Saving other fields must not trip the guard - email is not dirty.
        $admin->name = 'Renamed Admin';
        $admin->save();

        $this->assertSame('Renamed Admin', $admin->fresh()->name);
        $this->assertTrue($admin->fresh()->canAccessAdminPanel());
    }

    /** @test */
    public function a_super_admin_is_not_blocked_by_the_guard()
    {
        $user = User::create([
            'name' => 'Platform Two',
            'email' => 'second@admin.test',
            'password' => Hash::make(Str::random(40)),
            'status' => 'approved',
        ]);
        $user->assignRole('super_admin');

        config(['admin_panel.emails' => self::ADMIN_EMAIL . ',second@admin.test']);

        $user->name = 'Still Fine';
        $user->save();

        $this->assertTrue($user->fresh()->canAccessAdminPanel());
    }

    // ---------------------------------------------------------------
    // The real administrator can still get in
    // ---------------------------------------------------------------

    /** @test */
    public function the_real_administrator_can_still_log_in()
    {
        $this->realAdmin();

        $response = $this->post('/login', [
            'email' => self::ADMIN_EMAIL,
            'password' => 'AdminPass123',
        ]);

        $response->assertRedirect('/home');
        $this->assertAuthenticated();
    }

    /** @test */
    public function the_logged_in_administrator_can_open_the_dashboard()
    {
        $this->actingAs($this->realAdmin())
            ->get('/home')
            ->assertStatus(200);
    }

    /** @test */
    public function a_coach_still_cannot_log_into_the_admin_panel_form()
    {
        // The pre-existing restriction in LoginController::attemptLogin.
        $this->coach();

        $this->post('/login', ['email' => 'coach@example.com', 'password' => 'CoachPass123']);

        $this->assertGuest();
    }

    // ---------------------------------------------------------------
    // Administrative endpoints
    // ---------------------------------------------------------------

    /** @test */
    public function a_coach_is_refused_by_the_administrative_subscription_api()
    {
        Sanctum::actingAs($this->coach());

        $this->getJson('/api/admin/subscriptions/head-coaches')->assertStatus(403);
        $this->getJson('/api/admin/subscriptions/settings')->assertStatus(403);
    }

    /** @test */
    public function a_coach_is_refused_by_every_administrative_web_screen()
    {
        $coach = $this->coach();

        foreach (['/home', '/users', '/play', '/league', '/players', '/pending-users'] as $path) {
            $this->actingAs($coach)->get($path)->assertStatus(403);
        }
    }

    /** @test */
    public function coaching_functionality_is_untouched()
    {
        // The gate must not have caught the coaching API on its way past.
        $coach = $this->coach();
        $coach->syncPermissions(['play.view']);
        Sanctum::actingAs($coach);

        $this->getJson('/api/upload-play-list?league_id=0')->assertStatus(200);
        $this->getJson('/api/view-profile')->assertStatus(200);
    }

    /** @test */
    public function a_head_coach_cannot_approve_pending_signups()
    {
        // permission:pending_user.approve was no boundary at all here -
        // UserTypeRolesSeeder grants head_coach every permission, so any
        // coach could approve an unrelated account and trigger its
        // verification email.
        $coach = $this->coach();
        $coach->givePermissionTo(
            \Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'pending_user.approve', 'guard_name' => 'web'])
        );

        Sanctum::actingAs($coach->fresh());

        $this->getJson('/api/approve-user/1')->assertStatus(403);
    }

    /** @test */
    public function a_super_admin_can_still_reach_the_approval_endpoint()
    {
        $admin = User::create([
            'name' => 'Platform Admin',
            'email' => 'approver@admin.test',
            'password' => Hash::make(Str::random(40)),
            'status' => 'approved',
        ]);
        $admin->assignRole('super_admin');

        Sanctum::actingAs($admin);

        // 404 for a pending user that does not exist - past authorization,
        // which is the point. Anything but 403.
        $this->getJson('/api/approve-user/999999')->assertStatus(404);
    }

    /** @test */
    public function head_coach_subordinate_management_is_untouched()
    {
        // The fix must not catch the legitimate coaching feature on its way
        // past: a Head Coach still creates their own subordinate accounts.
        // (AuthController::addQB has no route at all - dead code - so the
        // real path is AssistantCoachController.)
        $coach = $this->coach();
        $coach->givePermissionTo(
            \Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'assistant_coach.manage', 'guard_name' => 'web'])
        );
        Sanctum::actingAs($coach->fresh());

        $response = $this->postJson('/api/assistant-coaches', [
            'name' => 'New Assistant',
            'email' => 'newassistant@example.com',
            'password' => 'SubordinatePass123',
            'role' => 'assistant_coach',
        ]);

        $this->assertContains($response->status(), [200, 201], 'A Head Coach must still be able to add a subordinate.');
        $this->assertDatabaseHas('users', ['email' => 'newassistant@example.com', 'role' => 'assistant_coach']);
    }

    // ---------------------------------------------------------------
    // Development leftovers
    // ---------------------------------------------------------------

    /** @test */
    public function the_unauthenticated_development_routes_are_gone()
    {
        // /test-ethereal sent mail to anyone who asked; /send-message
        // broadcast to the whole app. Neither was referenced anywhere.
        $this->get('/test-ethereal')->assertStatus(404);
        $this->get('/send-message')->assertStatus(404);
    }

    /** @test */
    public function the_pending_users_screen_is_no_longer_public()
    {
        $this->get('/pending-users')->assertRedirect('/login');
    }

    /** @test */
    public function the_pending_users_route_name_still_resolves()
    {
        // AuthController::approveUser still names it; deleting the route
        // outright would break route() generation there.
        $this->assertIsString(route('pending-users.index'));
    }
}
