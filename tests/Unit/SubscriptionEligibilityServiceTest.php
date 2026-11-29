<?php

namespace Tests\Unit;

use App\Models\SystemSetting;
use App\Models\User;
use App\Models\WordPressSubscription;
use App\Services\SubscriptionEligibilityService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * SubscriptionEligibilityService backs EnsureSubscriptionIsActive and the
 * login check in AuthController - both gated behind the
 * 'subscription_enforcement_enabled' system setting (default OFF), but this
 * service's own isEligible() logic is unconditional and is exercised
 * directly here regardless of that flag.
 */
class SubscriptionEligibilityServiceTest extends TestCase
{
    use DatabaseTransactions;

    private function headCoach(array $overrides = []): User
    {
        return User::create(array_merge([
            'name' => 'Head Coach',
            'email' => 'hc-'.uniqid().'@example.com',
            'password' => Hash::make('secret123'),
            'role' => 'head_coach',
            'status' => 'approved',
        ], $overrides));
    }

    private function subscription(User $user, array $overrides = []): WordPressSubscription
    {
        return WordPressSubscription::create(array_merge([
            'user_id' => $user->id,
            'external_customer_id' => 'cus_'.uniqid(),
            'external_subscription_id' => 'sub_'.uniqid(),
            'plan' => 'pro',
            'status' => 'active',
            'payment_status' => 'paid',
        ], $overrides));
    }

    /** @test */
    public function a_head_coach_with_no_subscription_rows_at_all_is_not_eligible()
    {
        // Phase 4 removes the old unconditional legacy grandfather clause -
        // an account with zero wordpress_subscriptions rows is no longer
        // eligible by default. It needs an explicit Super Admin override.
        $user = $this->headCoach();

        $this->assertFalse(app(SubscriptionEligibilityService::class)->isEligible($user));
    }

    /** @test */
    public function a_head_coach_with_an_active_paid_subscription_is_eligible()
    {
        $user = $this->headCoach();
        $this->subscription($user, ['status' => 'active', 'payment_status' => 'paid', 'last_paid_through_at' => now()->addDays(10)]);

        $this->assertTrue(app(SubscriptionEligibilityService::class)->isEligible($user));
    }

    /** @test */
    public function a_head_coach_with_only_a_cancelled_subscription_and_no_grace_period_is_not_eligible()
    {
        $user = $this->headCoach();
        $this->subscription($user, [
            'status' => 'canceled',
            'payment_status' => 'paid',
            'expires_at' => now()->subDay(),
            'last_paid_through_at' => now()->subDay(),
        ]);

        $this->assertFalse(app(SubscriptionEligibilityService::class)->isEligible($user));
    }

    /** @test */
    public function a_subscription_past_its_expires_at_is_not_eligible_even_if_marked_active()
    {
        $user = $this->headCoach();
        $this->subscription($user, [
            'status' => 'active',
            'payment_status' => 'paid',
            'expires_at' => now()->subDay(),
            'last_paid_through_at' => now()->subDay(),
        ]);

        $this->assertFalse(app(SubscriptionEligibilityService::class)->isEligible($user));
    }

    /** @test */
    public function a_subordinate_coach_inherits_their_head_coachs_eligibility()
    {
        $headCoach = $this->headCoach();
        $this->subscription($headCoach, [
            'status' => 'canceled',
            'payment_status' => 'paid',
            'expires_at' => now()->subDay(),
            'last_paid_through_at' => now()->subDay(),
        ]);

        $assistant = User::create([
            'name' => 'Assistant',
            'email' => 'assistant-'.uniqid().'@example.com',
            'password' => Hash::make('secret123'),
            'role' => 'assistant_coach',
            'status' => 'approved',
            'head_coach_id' => $headCoach->id,
        ]);

        $this->assertFalse(app(SubscriptionEligibilityService::class)->isEligible($assistant));
    }

    /** @test */
    public function a_super_admin_is_always_eligible_regardless_of_subscription_state()
    {
        $superAdmin = $this->headCoach();
        $superAdmin->assignRole('super_admin');

        $this->assertTrue(app(SubscriptionEligibilityService::class)->isEligible($superAdmin));
    }

    /** @test */
    public function an_override_makes_a_head_coach_eligible_with_no_subscription_at_all()
    {
        $user = $this->headCoach();
        $user->setSubscriptionOverride(true, 1);

        $this->assertTrue(app(SubscriptionEligibilityService::class)->isEligible($user->fresh()));
    }

    /** @test */
    public function disabling_the_override_immediately_restores_normal_checking()
    {
        $user = $this->headCoach();
        $user->setSubscriptionOverride(true, 1);
        $this->assertTrue(app(SubscriptionEligibilityService::class)->isEligible($user->fresh()));

        $user->setSubscriptionOverride(false, 1);
        $this->assertFalse(app(SubscriptionEligibilityService::class)->isEligible($user->fresh()));
    }

    /** @test */
    public function a_subordinate_inherits_their_head_coachs_override()
    {
        $headCoach = $this->headCoach();
        $headCoach->setSubscriptionOverride(true, 1);

        $assistant = User::create([
            'name' => 'Assistant',
            'email' => 'assistant-'.uniqid().'@example.com',
            'password' => Hash::make('secret123'),
            'role' => 'assistant_coach',
            'status' => 'approved',
            'head_coach_id' => $headCoach->id,
        ]);

        $this->assertTrue(app(SubscriptionEligibilityService::class)->isEligible($assistant));
    }

    /** @test */
    public function a_user_who_never_successfully_paid_never_gets_grace_period_access()
    {
        SystemSetting::setInt('subscription_grace_period_days', 30, null);

        $user = $this->headCoach();
        $this->subscription($user, [
            'status' => 'past_due',
            'payment_status' => 'failed',
            'expires_at' => null,
            'last_paid_through_at' => null,
        ]);

        $this->assertFalse(app(SubscriptionEligibilityService::class)->isEligible($user));
    }

    /** @test */
    public function grace_period_of_zero_days_grants_no_extra_access_past_expiry()
    {
        SystemSetting::setInt('subscription_grace_period_days', 0, null);

        $user = $this->headCoach();
        $this->subscription($user, [
            'status' => 'canceled',
            'payment_status' => 'paid',
            'expires_at' => now()->subMinute(),
            'last_paid_through_at' => now()->subMinute(),
        ]);

        $this->assertFalse(app(SubscriptionEligibilityService::class)->isEligible($user));
    }

    /** @test */
    public function a_configurable_grace_period_grants_access_before_the_cutoff()
    {
        foreach ([5, 14, 21] as $graceDays) {
            SystemSetting::setInt('subscription_grace_period_days', $graceDays, null);

            $user = $this->headCoach();
            $this->subscription($user, [
                'status' => 'canceled',
                'payment_status' => 'paid',
                'expires_at' => now()->subDays($graceDays - 1),
                'last_paid_through_at' => now()->subDays($graceDays - 1),
            ]);

            $this->assertTrue(
                app(SubscriptionEligibilityService::class)->isEligible($user),
                "expected eligible within a {$graceDays}-day grace period"
            );
        }
    }

    /** @test */
    public function access_ends_exactly_at_the_grace_period_cutoff()
    {
        SystemSetting::setInt('subscription_grace_period_days', 5, null);

        $user = $this->headCoach();
        // A few seconds inside the 5-day window, not exactly 5 days ago -
        // "exactly at now()" would be flaky: a few milliseconds elapse
        // between building this fixture and isEligible()'s own now() call.
        $this->subscription($user, [
            'status' => 'canceled',
            'payment_status' => 'paid',
            'expires_at' => now()->subDays(5)->addSeconds(10),
            'last_paid_through_at' => now()->subDays(5)->addSeconds(10),
        ]);

        // At the cutoff (now <= expiry + grace) access still holds.
        $this->assertTrue(app(SubscriptionEligibilityService::class)->isEligible($user));
    }

    /** @test */
    public function access_ends_after_the_grace_period_cutoff()
    {
        SystemSetting::setInt('subscription_grace_period_days', 5, null);

        $user = $this->headCoach();
        $this->subscription($user, [
            'status' => 'canceled',
            'payment_status' => 'paid',
            'expires_at' => now()->subDays(6),
            'last_paid_through_at' => now()->subDays(6),
        ]);

        $this->assertFalse(app(SubscriptionEligibilityService::class)->isEligible($user));
    }

    /** @test */
    public function a_failed_renewal_does_not_extend_the_grace_period_window()
    {
        SystemSetting::setInt('subscription_grace_period_days', 5, null);

        $user = $this->headCoach();
        $subscription = $this->subscription($user, [
            'status' => 'active',
            'payment_status' => 'paid',
            'expires_at' => now()->subDays(3),
            'last_paid_through_at' => now()->subDays(3),
        ]);

        // A failed renewal attempt updates status/payment_status but - per
        // resolveLastPaidThroughAt() - never advances last_paid_through_at.
        $subscription->update(['status' => 'past_due', 'payment_status' => 'failed']);

        $this->assertTrue(
            app(SubscriptionEligibilityService::class)->isEligible($user),
            'still within the original grace window'
        );
        $this->assertEquals(
            now()->subDays(3)->toDateTimeString(),
            $subscription->fresh()->last_paid_through_at->toDateTimeString(),
            'the failed renewal must not have moved the grace-period anchor'
        );
    }

    /** @test */
    public function a_successful_renewal_restores_normal_eligibility_past_the_old_grace_cutoff()
    {
        SystemSetting::setInt('subscription_grace_period_days', 5, null);

        $user = $this->headCoach();
        $subscription = $this->subscription($user, [
            'status' => 'canceled',
            'payment_status' => 'paid',
            'expires_at' => now()->subDays(10), // already outside the 5-day grace window
            'last_paid_through_at' => now()->subDays(10),
        ]);

        $this->assertFalse(app(SubscriptionEligibilityService::class)->isEligible($user));

        $subscription->update([
            'status' => 'active',
            'payment_status' => 'paid',
            'expires_at' => now()->addDays(30),
            'last_paid_through_at' => now()->addDays(30),
        ]);

        $this->assertTrue(app(SubscriptionEligibilityService::class)->isEligible($user->fresh()));
    }

    /**
     * Phase 6: WooCommerce Stripe Gateway (no WooCommerce Subscriptions)
     * provisions via a PaymentIntent-mode row - no external_subscription_id
     * at all, a plan_key instead of a Stripe Price id, append-only across
     * renewals. This service was built entirely against the Subscription
     * shape; this proves it needed zero changes for the new row shape, since
     * it only ever reads status/payment_status/last_paid_through_at.
     */
    /** @test */
    public function a_payment_intent_mode_row_is_eligible_identically_to_a_subscription_mode_row()
    {
        $user = $this->headCoach();
        WordPressSubscription::create([
            'user_id' => $user->id,
            'external_customer_id' => 'cus_'.uniqid(),
            'external_subscription_id' => null,
            'external_payment_reference' => 'pi_'.uniqid(),
            'plan' => 'Monthly',
            'plan_key' => 'monthly',
            'payment_type' => 'payment_intent',
            'status' => 'active',
            'payment_status' => 'paid',
            'starts_at' => now(),
            'expires_at' => now()->addDays(30),
            'last_paid_through_at' => now()->addDays(30),
        ]);

        $this->assertTrue(app(SubscriptionEligibilityService::class)->isEligible($user));
    }

    /** @test */
    public function a_payment_intent_mode_rows_expiry_is_grace_period_eligible_the_same_way()
    {
        SystemSetting::setInt('subscription_grace_period_days', 5, null);

        $user = $this->headCoach();
        WordPressSubscription::create([
            'user_id' => $user->id,
            'external_customer_id' => 'cus_'.uniqid(),
            'external_payment_reference' => 'pi_'.uniqid(),
            'plan' => 'Monthly',
            'plan_key' => 'monthly',
            'payment_type' => 'payment_intent',
            'status' => 'active',
            'payment_status' => 'paid',
            'starts_at' => now()->subDays(33),
            'expires_at' => now()->subDays(3),
            'last_paid_through_at' => now()->subDays(3),
        ]);

        $this->assertTrue(app(SubscriptionEligibilityService::class)->isEligible($user));
    }
}
