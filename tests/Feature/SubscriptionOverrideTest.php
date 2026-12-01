<?php

namespace Tests\Feature;

use App\Models\SystemSetting;
use App\Models\User;
use App\Models\WordPressSubscription;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SubscriptionOverrideTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        // StripeService is constructor-injected into StripeWebhookController,
        // so the container needs *some* key to build it even for a request
        // that's rejected before any real Stripe call (invalid signature).
        config(['services.stripe.secret' => 'sk_test_dummy_for_tests']);
        config(['services.stripe.webhook_secret' => 'whsec_test_secret']);
    }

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
    public function a_non_super_admin_cannot_toggle_a_subscription_override()
    {
        $headCoach = $this->headCoach();
        $target = $this->headCoach();

        $response = $this->actingAs($headCoach, 'sanctum')
            ->patchJson("/api/admin/subscriptions/head-coaches/{$target->id}/override", ['enabled' => true]);

        $response->assertStatus(403);
        $this->assertFalse((bool) $target->fresh()->subscription_access_override);
    }

    /** @test */
    public function a_super_admin_can_enable_and_disable_an_override_with_an_audit_trail()
    {
        $superAdmin = $this->superAdmin();
        $target = $this->headCoach();

        $this->actingAs($superAdmin, 'sanctum')
            ->patchJson("/api/admin/subscriptions/head-coaches/{$target->id}/override", ['enabled' => true])
            ->assertStatus(200)
            ->assertJsonFragment(['subscription_access_override' => true]);

        $target->refresh();
        $this->assertTrue((bool) $target->subscription_access_override);
        $this->assertEquals($superAdmin->id, $target->subscription_override_updated_by);
        $this->assertNotNull($target->subscription_override_updated_at);

        $this->actingAs($superAdmin, 'sanctum')
            ->patchJson("/api/admin/subscriptions/head-coaches/{$target->id}/override", ['enabled' => false])
            ->assertStatus(200)
            ->assertJsonFragment(['subscription_access_override' => false]);

        $this->assertFalse((bool) $target->fresh()->subscription_access_override);
    }

    /** @test */
    public function the_override_field_cannot_be_set_through_mass_assignment()
    {
        // subscription_access_override is deliberately absent from
        // User::$fillable - confirm a create() call carrying it is ignored.
        $user = User::create([
            'name' => 'Mass Assignment Test',
            'email' => 'mass-'.uniqid().'@example.com',
            'password' => Hash::make('secret123'),
            'role' => 'head_coach',
            'status' => 'approved',
            'subscription_access_override' => true,
        ]);

        $this->assertFalse((bool) $user->fresh()->subscription_access_override);
    }

    /** @test */
    public function a_super_admin_can_update_the_grace_period_setting()
    {
        $superAdmin = $this->superAdmin();

        $this->actingAs($superAdmin, 'sanctum')
            ->putJson('/api/admin/subscriptions/settings', ['subscription_grace_period_days' => 14])
            ->assertStatus(200);

        $this->assertEquals(14, SystemSetting::getInt('subscription_grace_period_days', 0));
    }

    /** @test */
    public function enforcement_stays_off_by_default_so_an_existing_account_with_no_subscription_still_logs_in()
    {
        $user = $this->headCoach();

        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'secret123'])
            ->assertStatus(200);
    }

    /** @test */
    public function once_enforcement_is_enabled_a_head_coach_without_an_eligible_subscription_cannot_login()
    {
        SystemSetting::setBool('subscription_enforcement_enabled', true, null);
        $user = $this->headCoach();

        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'secret123'])
            ->assertStatus(401)
            ->assertJsonFragment(['code' => 'SUBSCRIPTION_INACTIVE']);
    }

    /** @test */
    public function a_super_admin_can_still_login_while_enforcement_is_enabled_with_no_subscription()
    {
        SystemSetting::setBool('subscription_enforcement_enabled', true, null);
        $superAdmin = $this->superAdmin();

        $this->postJson('/api/login', ['email' => $superAdmin->email, 'password' => 'secret123'])
            ->assertStatus(200);
    }

    /** @test */
    public function an_existing_token_loses_protected_access_the_moment_enforcement_is_enabled_and_the_subscription_is_ineligible()
    {
        $user = $this->headCoach();
        $subscription = WordPressSubscription::create([
            'user_id' => $user->id,
            'external_customer_id' => 'cus_'.uniqid(),
            'external_subscription_id' => 'sub_'.uniqid(),
            'plan' => 'pro',
            'status' => 'active',
            'payment_status' => 'paid',
            'last_paid_through_at' => now()->addDays(30),
        ]);

        SystemSetting::setBool('subscription_enforcement_enabled', true, null);

        // Still eligible - works.
        $this->actingAs($user, 'sanctum')->getJson('/api/assistant-coaches')->assertStatus(200);

        // Subscription lapses (e.g. a cancellation webhook landed) - the
        // SAME token must now be rejected, with no new login required.
        // ->fresh() here only re-loads the PHP test object so this
        // simulated second request sees the DB update (a real request
        // always resolves a brand-new, uncached model from the token) - it
        // is not re-authenticating or issuing a new token.
        $subscription->update(['status' => 'canceled', 'payment_status' => 'paid']);

        $this->actingAs($user->fresh(), 'sanctum')
            ->getJson('/api/assistant-coaches')
            ->assertStatus(401)
            ->assertJsonFragment(['code' => 'SUBSCRIPTION_INACTIVE']);
    }

    /** @test */
    public function logout_is_never_blocked_by_an_ineligible_subscription()
    {
        SystemSetting::setBool('subscription_enforcement_enabled', true, null);
        $user = $this->headCoach(); // no subscription, no override

        $this->actingAs($user, 'sanctum')->postJson('/api/logout')->assertStatus(200);
    }

    /** @test */
    public function change_password_is_never_blocked_by_an_ineligible_subscription()
    {
        SystemSetting::setBool('subscription_enforcement_enabled', true, null);
        $user = $this->headCoach(['password' => Hash::make('oldpassword')]);

        $this->actingAs($user, 'sanctum')->postJson('/api/change-password', [
            'old_password' => 'oldpassword',
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ])->assertStatus(200);
    }

    /** @test */
    public function the_stripe_webhook_and_wordpress_integration_endpoints_are_unaffected_by_enforcement()
    {
        SystemSetting::setBool('subscription_enforcement_enabled', true, null);

        // No signature/secret supplied, but the response must come from
        // those controllers' own auth (400/401), never a subscription gate.
        $this->postJson('/api/integrations/stripe/webhook', [])->assertStatus(400);
        config(['services.wordpress.sync_secret' => 'test-secret']);
        $this->postJson('/api/integrations/wordpress/subscription', [])->assertStatus(401);
    }
}
