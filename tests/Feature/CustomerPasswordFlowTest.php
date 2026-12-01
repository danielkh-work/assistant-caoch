<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\CustomerPasswordReset;
use App\Notifications\PasswordSetupLink;
use App\Services\PasswordSetupLinkSender;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Where a customer's password links point, and who the Blade admin panel
 * lets in.
 *
 * Both halves of one incident: a Head Coach provisioned from WordPress
 * followed a setup link, landed on the API's own Blade reset page, and that
 * page signed them into the web session and dropped them on /home - the
 * administrative dashboard, with global counts and every management screen
 * reachable. Two separate defects had to line up for that, and these cover
 * both independently.
 */
class CustomerPasswordFlowTest extends TestCase
{
    use DatabaseTransactions;

    private const FRONTEND = 'https://staging.app.humandashboard.ca';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.frontend_url' => self::FRONTEND]);
    }

    private function coach(string $email = 'coach@example.com', string $role = 'head_coach'): User
    {
        $user = User::create([
            'name' => 'Coach',
            'email' => $email,
            'password' => Hash::make(Str::random(40)),
            'role' => $role,
            'status' => 'approved',
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function admin(string $email = 'human@admin.com'): User
    {
        // The real admin account: allow-listed by address in
        // config/admin_panel.php. Note its `role` column still reads
        // head_coach, because the enum has no administrator value - which
        // is exactly why the gate cannot use that column.
        // The admin-email guard has to be lifted deliberately, which is
        // exactly the point of it - nothing else may claim this address.
        return User::withAdminEmailAssignment(fn () => User::create([
            'name' => 'Platform Admin',
            'email' => $email,
            'password' => Hash::make(Str::random(40)),
            'status' => 'approved',
        ]));
    }

    private function superAdmin(string $email = 'super@admin.com'): User
    {
        $user = $this->admin($email);
        $user->assignRole('super_admin');

        return $user;
    }

    // ---------------------------------------------------------------
    // 2 + 5: emails point at the Vue frontend
    // ---------------------------------------------------------------

    /** @test */
    public function the_setup_link_points_at_the_vue_frontend_not_the_blade_page()
    {
        $user = $this->coach();
        $token = Password::broker()->createToken($user);

        $url = (new PasswordSetupLink($token))->toMail($user)->actionUrl;

        $this->assertStringStartsWith(self::FRONTEND . '/reset-password?', $url);
        $this->assertStringContainsString('token=' . $token, $url);
        $this->assertStringContainsString('email=' . rawurlencode($user->email), $url);
        $this->assertStringNotContainsString('/password/reset', $url);
    }

    /** @test */
    public function a_customer_forgot_password_email_points_at_the_vue_frontend()
    {
        $user = $this->coach();
        $token = Password::broker()->createToken($user);

        $url = (new CustomerPasswordReset($token))->toMail($user)->actionUrl;

        $this->assertStringStartsWith(self::FRONTEND . '/reset-password?', $url);
        $this->assertStringNotContainsString('/password/reset', $url);
    }

    /** @test */
    public function the_frontend_url_is_environment_configurable()
    {
        config(['app.frontend_url' => 'https://app.example.test/']);

        $user = $this->coach();
        $url = (new CustomerPasswordReset(Password::broker()->createToken($user)))->toMail($user)->actionUrl;

        // Trailing slash on the configured value must not produce a double
        // slash in the link.
        $this->assertStringStartsWith('https://app.example.test/reset-password?', $url);
    }

    /** @test */
    public function a_coach_requesting_a_reset_gets_the_customer_notification()
    {
        Notification::fake();

        $user = $this->coach();
        Password::sendResetLink(['email' => $user->email]);

        Notification::assertSentTo($user, CustomerPasswordReset::class);
        Notification::assertNotSentTo($user, ResetPassword::class);
    }

    // ---------------------------------------------------------------
    // 8: administrators keep the Blade flow
    // ---------------------------------------------------------------

    /** @test */
    public function an_administrator_still_gets_the_blade_reset_link()
    {
        Notification::fake();

        $admin = $this->admin();
        Password::sendResetLink(['email' => $admin->email]);

        Notification::assertSentTo($admin, ResetPassword::class);
        Notification::assertNotSentTo($admin, CustomerPasswordReset::class);
    }

    /** @test */
    public function the_administrator_reset_link_still_points_at_the_blade_page()
    {
        $admin = $this->admin();
        $url = (new ResetPassword(Password::broker()->createToken($admin)))->toMail($admin)->actionUrl;

        $this->assertStringContainsString('/password/reset/', $url);
        $this->assertStringNotContainsString(self::FRONTEND, $url);
    }

    // ---------------------------------------------------------------
    // 7: who may reach the admin panel
    // ---------------------------------------------------------------

    /** @test */
    public function every_coaching_role_is_classified_as_a_coaching_account()
    {
        foreach (User::COACHING_ROLES as $role) {
            $user = $this->coach($role . '@example.com', $role);

            $this->assertTrue($user->isCoachingAccount(), "{$role} should be a coaching account.");
            $this->assertFalse($user->canAccessAdminPanel(), "{$role} must not reach the admin panel.");
        }
    }

    /** @test */
    public function a_coaching_role_is_caught_even_when_only_the_column_is_set()
    {
        // Legacy rows carry the column without the Spatie role. A gate that
        // trusts only one of the two is a gate with a hole in it.
        $user = User::create([
            'name' => 'Column Only',
            'email' => 'columnonly@example.com',
            'password' => Hash::make(Str::random(40)),
            'role' => 'head_coach',
            'status' => 'approved',
        ]);

        $this->assertTrue($user->isCoachingAccount());
        $this->assertFalse($user->canAccessAdminPanel());
    }

    /** @test */
    public function a_coaching_role_is_caught_even_when_only_the_spatie_role_is_set()
    {
        $user = User::create([
            'name' => 'Role Only',
            'email' => 'roleonly@example.com',
            'password' => Hash::make(Str::random(40)),
            'status' => 'approved',
        ]);
        $user->assignRole('head_coach');

        $this->assertTrue($user->fresh()->isCoachingAccount());
        $this->assertFalse($user->fresh()->canAccessAdminPanel());
    }

    /** @test */
    public function existing_administrators_keep_their_access()
    {
        $this->assertTrue($this->admin()->canAccessAdminPanel());
        $this->assertTrue($this->superAdmin()->canAccessAdminPanel());
    }

    /** @test */
    public function a_head_coach_cannot_open_the_admin_dashboard()
    {
        $this->actingAs($this->coach())
            ->get('/home')
            ->assertStatus(403);
    }

    /** @test */
    public function a_head_coach_cannot_reach_the_administrative_management_screens()
    {
        $coach = $this->coach();

        foreach (array('/home', '/users', '/play', '/league', '/players') as $path) {
            $this->actingAs($coach)
                ->get($path)
                ->assertStatus(403);
        }
    }

    /** @test */
    public function every_subordinate_coaching_role_is_refused_too()
    {
        foreach (array('assistant_coach', 'performance_coach', 'qb') as $role) {
            $this->actingAs($this->coach($role . '2@example.com', $role))
                ->get('/home')
                ->assertStatus(403);
        }
    }

    /** @test */
    public function a_coaching_account_asking_for_json_is_refused_with_403()
    {
        $this->actingAs($this->coach())
            ->getJson('/home')
            ->assertStatus(403);
    }

    /** @test */
    public function an_administrator_can_still_open_the_admin_dashboard()
    {
        $this->actingAs($this->admin())
            ->get('/home')
            ->assertStatus(200);
    }

    // ---------------------------------------------------------------
    // 6: no automatic authentication
    // ---------------------------------------------------------------

    /** @test */
    public function resetting_through_the_api_never_creates_a_session()
    {
        $user = $this->coach();
        $token = Password::broker()->createToken($user);

        $this->postJson('/api/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'BrandNewPass123',
            'password_confirmation' => 'BrandNewPass123',
        ])->assertStatus(200);

        $this->assertGuest();
        $this->assertTrue(Hash::check('BrandNewPass123', $user->fresh()->password));
    }

    /** @test */
    public function a_coach_who_somehow_uses_the_blade_form_is_not_logged_in()
    {
        // Defence in depth: customers no longer receive this link at all,
        // but if one is reached the password must still be set without
        // handing out an admin-panel session - that was the original bug.
        $user = $this->coach();
        $token = Password::broker()->createToken($user);

        $response = $this->post('/password/reset', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'ViaBladePass123',
            'password_confirmation' => 'ViaBladePass123',
        ]);

        $this->assertTrue(Hash::check('ViaBladePass123', $user->fresh()->password));
        $this->assertGuest();
        $response->assertRedirect(self::FRONTEND . '/login?reset=1');
    }

    /** @test */
    public function an_administrator_using_the_blade_form_is_still_logged_in_as_before()
    {
        $admin = $this->admin();
        $token = Password::broker()->createToken($admin);

        $response = $this->post('/password/reset', [
            'token' => $token,
            'email' => $admin->email,
            'password' => 'AdminNewPass123',
            'password_confirmation' => 'AdminNewPass123',
        ]);

        $this->assertAuthenticatedAs($admin);
        $response->assertRedirect('/home');
    }

    // ---------------------------------------------------------------
    // 9: token lifecycle through the customer path
    // ---------------------------------------------------------------

    /** @test */
    public function a_valid_token_sets_the_password_once()
    {
        $user = $this->coach();
        $token = Password::broker()->createToken($user);

        $this->postJson('/api/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'FirstChoice123',
            'password_confirmation' => 'FirstChoice123',
        ])->assertStatus(200);

        $replay = $this->postJson('/api/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'SecondChoice456',
            'password_confirmation' => 'SecondChoice456',
        ]);

        $this->assertNotSame(200, $replay->status(), 'A used token must not work twice.');
        $this->assertTrue(Hash::check('FirstChoice123', $user->fresh()->password));
    }

    /** @test */
    public function an_expired_token_is_refused_through_the_api()
    {
        $user = $this->coach();
        $token = Password::broker()->createToken($user);

        DB::table('password_reset_tokens')
            ->where('email', $user->email)
            ->update(['created_at' => now()->subMinutes(61)]);

        $response = $this->postJson('/api/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'TooLateNow123',
            'password_confirmation' => 'TooLateNow123',
        ]);

        $this->assertNotSame(200, $response->status());
        $this->assertFalse(Hash::check('TooLateNow123', $user->fresh()->password));
    }

    /** @test */
    public function an_invalid_token_is_refused_through_the_api()
    {
        $user = $this->coach();
        Password::broker()->createToken($user);

        $response = $this->postJson('/api/reset-password', [
            'token' => 'not-a-real-token',
            'email' => $user->email,
            'password' => 'ForgedAttempt123',
            'password_confirmation' => 'ForgedAttempt123',
        ]);

        $this->assertNotSame(200, $response->status());
        $this->assertFalse(Hash::check('ForgedAttempt123', $user->fresh()->password));
    }

    /** @test */
    public function the_provisioning_setup_link_still_works_end_to_end()
    {
        Notification::fake();

        $user = $this->coach('newcoach@example.com');
        $this->assertSame(PasswordSetupLinkSender::SENT, app(PasswordSetupLinkSender::class)->send($user));

        Notification::assertSentTo($user, PasswordSetupLink::class, function ($notification) use ($user) {
            $url = $notification->toMail($user)->actionUrl;

            return str_starts_with($url, self::FRONTEND . '/reset-password?');
        });
    }
}
