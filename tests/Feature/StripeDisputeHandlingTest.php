<?php

namespace Tests\Feature;

use App\Models\PaymentDispute;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\WordPressSubscription;
use App\Services\StripeDisputeHandler;
use App\Services\SubscriptionEligibilityService;
use App\Services\SubscriptionEntitlementCalculator;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Chargebacks, and the entitlement arithmetic they expose.
 *
 * The hard part is not suspending access - it is that `expires_at` on each
 * subscription row is cumulative. extendFromCurrentAccess() builds a
 * renewal's date on top of the previous payment's, so taking one payment
 * away cannot be done by editing its own row: the next row is still
 * carrying its days. These pin down that revoking removes exactly the
 * disputed payment's time, and that winning the dispute puts back exactly
 * that window and not a day more.
 */
class StripeDisputeHandlingTest extends TestCase
{
    use DatabaseTransactions;

    private function coach(): User
    {
        $user = User::create([
            'name' => 'Disputed Coach',
            'email' => 'disputed' . Str::random(6) . '@example.com',
            'password' => Hash::make('TheirPassword123'),
            'role' => 'head_coach',
            'status' => 'approved',
            'external_customer_id' => 'cus_' . Str::random(8),
        ]);
        $user->assignRole('head_coach');

        return $user;
    }

    /**
     * A payment, recorded the way provisioning records one.
     */
    private function payment(User $user, string $ref, string $startsAt, int $days, ?string $paidThrough = null): WordPressSubscription
    {
        $start = now()->parse($startsAt);
        $through = $paidThrough ? now()->parse($paidThrough) : $start->copy()->addDays($days);

        return WordPressSubscription::create([
            'user_id' => $user->id,
            'external_customer_id' => $user->external_customer_id,
            'external_payment_reference' => $ref,
            'plan' => 'Monthly_starter',
            'plan_key' => 'monthly_starter',
            'granted_days' => $days,
            'payment_type' => 'payment_intent',
            'status' => 'active',
            'payment_status' => 'paid',
            'starts_at' => $start,
            'expires_at' => $through,
            'last_paid_through_at' => $through,
            'payment_amount' => 12900,
            'payment_currency' => 'cad',
        ]);
    }

    private function dispute(string $ref, string $status, string $id = 'dp_1', array $extra = []): object
    {
        return (object) array_merge([
            'id' => $id,
            'payment_intent' => $ref,
            'status' => $status,
            'reason' => 'fraudulent',
            'amount' => 12900,
            'currency' => 'cad',
        ], $extra);
    }

    private function handler(): StripeDisputeHandler
    {
        return app(StripeDisputeHandler::class);
    }

    private function eligible(User $user): bool
    {
        return app(SubscriptionEligibilityService::class)->isEligible($user->fresh());
    }

    // ---------------------------------------------------------------
    // Opening a dispute
    // ---------------------------------------------------------------

    /** @test */
    public function opening_a_dispute_suspends_that_payment_immediately()
    {
        $user = $this->coach();
        $this->payment($user, 'pi_only', now()->subDays(5)->toDateTimeString(), 30);

        $this->assertTrue($this->eligible($user));

        $this->handler()->handle($this->dispute('pi_only', 'needs_response'), 'charge.dispute.created', now());

        $this->assertFalse($this->eligible($user), 'A disputed payment must stop granting access at once.');
        $this->assertSame('needs_response', WordPressSubscription::where('external_payment_reference', 'pi_only')->first()->dispute_status);
    }

    /** @test */
    public function the_dispute_is_recorded_with_its_details()
    {
        $user = $this->coach();
        $this->payment($user, 'pi_only', now()->subDays(5)->toDateTimeString(), 30);

        $this->handler()->handle($this->dispute('pi_only', 'needs_response'), 'charge.dispute.created', now());

        $this->assertDatabaseHas('payment_disputes', [
            'stripe_dispute_id' => 'dp_1',
            'external_payment_reference' => 'pi_only',
            'user_id' => $user->id,
            'status' => 'needs_response',
            'reason' => 'fraudulent',
            'amount' => 12900,
        ]);
    }

    /** @test */
    public function subordinates_lose_access_with_their_head_coach()
    {
        $user = $this->coach();
        $this->payment($user, 'pi_only', now()->subDays(5)->toDateTimeString(), 30);

        $sub = User::create([
            'name' => 'Assistant', 'email' => 'sub' . Str::random(5) . '@example.com',
            'password' => Hash::make(Str::random(40)), 'role' => 'assistant_coach',
            'status' => 'approved', 'head_coach_id' => $user->id,
        ]);
        $sub->assignRole('assistant_coach');

        $this->assertTrue($this->eligible($sub));

        $this->handler()->handle($this->dispute('pi_only', 'needs_response'), 'charge.dispute.created', now());

        $this->assertFalse($this->eligible($sub), 'A subordinate inherits the block.');
    }

    /** @test */
    public function the_coaching_account_and_its_data_survive_a_dispute()
    {
        $user = $this->coach();
        $originalHash = $user->password;
        $this->payment($user, 'pi_only', now()->subDays(5)->toDateTimeString(), 30);

        $this->handler()->handle($this->dispute('pi_only', 'needs_response'), 'charge.dispute.created', now());

        $fresh = $user->fresh();
        $this->assertNotNull($fresh, 'The account must not be deleted.');
        $this->assertSame($originalHash, $fresh->password);
        $this->assertSame('head_coach', $fresh->role);
        $this->assertSame('approved', $fresh->status);
    }

    // ---------------------------------------------------------------
    // Stacked renewals - the arithmetic that was wrong
    // ---------------------------------------------------------------

    /** @test */
    public function disputing_an_earlier_payment_removes_only_its_own_days()
    {
        // Two stacked 30-day payments. Row B's stored date already contains
        // row A's days, so clearing row A alone would leave them intact.
        $user = $this->coach();
        $this->payment($user, 'pi_a', now()->subDays(10)->toDateTimeString(), 30);
        $this->payment($user, 'pi_b', now()->subDays(5)->toDateTimeString(), 30, now()->addDays(50)->toDateTimeString());

        $this->handler()->handle($this->dispute('pi_a', 'needs_response'), 'charge.dispute.created', now());

        $paidThrough = app(SubscriptionEntitlementCalculator::class)->paidThrough($user->fresh());

        // Only B remains: it started 5 days ago and grants 30, so ~25 days left.
        $this->assertNotNull($paidThrough);
        $this->assertTrue($paidThrough->greaterThan(now()->addDays(24)), 'B must still grant its own days.');
        $this->assertTrue(
            $paidThrough->lessThan(now()->addDays(26)),
            'A disputed payment must not keep contributing its days through a later row.'
        );
        $this->assertTrue($this->eligible($user), 'The valid payment still grants access.');
    }

    /** @test */
    public function disputing_every_payment_blocks_the_account()
    {
        $user = $this->coach();
        $this->payment($user, 'pi_a', now()->subDays(10)->toDateTimeString(), 30);
        $this->payment($user, 'pi_b', now()->subDays(5)->toDateTimeString(), 30, now()->addDays(50)->toDateTimeString());

        $this->handler()->handle($this->dispute('pi_a', 'needs_response', 'dp_a'), 'charge.dispute.created', now());
        $this->handler()->handle($this->dispute('pi_b', 'needs_response', 'dp_b'), 'charge.dispute.created', now());

        $this->assertFalse($this->eligible($user));
        $this->assertNull(app(SubscriptionEntitlementCalculator::class)->paidThrough($user->fresh()));
    }

    // ---------------------------------------------------------------
    // Won and lost
    // ---------------------------------------------------------------

    /** @test */
    public function winning_the_dispute_restores_access_without_extending_the_expiry()
    {
        $user = $this->coach();
        $this->payment($user, 'pi_only', now()->subDays(5)->toDateTimeString(), 30);
        $originalExpiry = WordPressSubscription::where('external_payment_reference', 'pi_only')->first()->expires_at->copy();

        $this->handler()->handle($this->dispute('pi_only', 'needs_response'), 'charge.dispute.created', now());
        $this->assertFalse($this->eligible($user));

        $this->handler()->handle($this->dispute('pi_only', 'won'), 'charge.dispute.closed', now());

        $this->assertTrue($this->eligible($user), 'A won dispute restores the payment.');

        $restored = WordPressSubscription::where('external_payment_reference', 'pi_only')->first()->expires_at;

        // The window is the original one, recomputed from its own start -
        // not the duration re-added from today.
        $this->assertEqualsWithDelta($originalExpiry->timestamp, $restored->timestamp, 5);
        $this->assertTrue($restored->lessThan(now()->addDays(26)), 'Winning must not push the expiry forward.');
    }

    /** @test */
    public function losing_the_dispute_revokes_the_payment_permanently()
    {
        $user = $this->coach();
        $this->payment($user, 'pi_only', now()->subDays(5)->toDateTimeString(), 30);

        $this->handler()->handle($this->dispute('pi_only', 'lost'), 'charge.dispute.closed', now());

        $this->assertFalse($this->eligible($user));
        $this->assertSame('lost', WordPressSubscription::where('external_payment_reference', 'pi_only')->first()->dispute_status);
        $this->assertNull(WordPressSubscription::where('external_payment_reference', 'pi_only')->first()->last_paid_through_at);
    }

    /** @test */
    public function funds_withdrawn_suspends_even_while_the_dispute_is_open()
    {
        $user = $this->coach();
        $this->payment($user, 'pi_only', now()->subDays(5)->toDateTimeString(), 30);

        // Stripe still calls it under_review, but the money is gone.
        $this->handler()->handle($this->dispute('pi_only', 'under_review'), 'charge.dispute.funds_withdrawn', now());

        $this->assertFalse($this->eligible($user));
        $this->assertSame('funds_withdrawn', PaymentDispute::where('stripe_dispute_id', 'dp_1')->first()->status);
        $this->assertNotNull(PaymentDispute::where('stripe_dispute_id', 'dp_1')->first()->funds_withdrawn_at);
    }

    /** @test */
    public function funds_reinstated_after_a_win_restores_access()
    {
        $user = $this->coach();
        $this->payment($user, 'pi_only', now()->subDays(5)->toDateTimeString(), 30);

        $this->handler()->handle($this->dispute('pi_only', 'under_review'), 'charge.dispute.funds_withdrawn', now());
        $this->assertFalse($this->eligible($user));

        $this->handler()->handle($this->dispute('pi_only', 'won'), 'charge.dispute.funds_reinstated', now());

        $this->assertTrue($this->eligible($user));
        $this->assertNotNull(PaymentDispute::where('stripe_dispute_id', 'dp_1')->first()->funds_reinstated_at);
    }

    /** @test */
    public function an_update_event_moves_the_status_without_closing_it()
    {
        $user = $this->coach();
        $this->payment($user, 'pi_only', now()->subDays(5)->toDateTimeString(), 30);

        $this->handler()->handle($this->dispute('pi_only', 'needs_response'), 'charge.dispute.created', now());
        $this->handler()->handle($this->dispute('pi_only', 'under_review'), 'charge.dispute.updated', now()->addMinute());

        $record = PaymentDispute::where('stripe_dispute_id', 'dp_1')->first();
        $this->assertSame('under_review', $record->status);
        $this->assertNull($record->closed_at);
        $this->assertFalse($this->eligible($user));
    }

    // ---------------------------------------------------------------
    // Grace period and overrides
    // ---------------------------------------------------------------

    /** @test */
    public function the_grace_period_cannot_extend_a_disputed_payment()
    {
        SystemSetting::setBool('subscription_enforcement_enabled', true, null);
        SystemSetting::setInt('subscription_grace_period_days', 30, null);

        $user = $this->coach();
        $this->payment($user, 'pi_only', now()->subDays(5)->toDateTimeString(), 30);

        $this->handler()->handle($this->dispute('pi_only', 'lost'), 'charge.dispute.closed', now());

        $this->assertFalse(
            $this->eligible($user),
            'A 30-day grace period must not keep a charged-back payment alive.'
        );
    }

    /** @test */
    public function a_super_admin_override_still_wins()
    {
        $user = $this->coach();
        $this->payment($user, 'pi_only', now()->subDays(5)->toDateTimeString(), 30);

        $this->handler()->handle($this->dispute('pi_only', 'lost'), 'charge.dispute.closed', now());
        $this->assertFalse($this->eligible($user));

        $user->forceFill([
            'subscription_access_override' => true,
            'subscription_override_updated_at' => now(),
        ])->save();

        $this->assertTrue($this->eligible($user), 'An explicit override is a deliberate decision and must hold.');

        // ...and it is auditable.
        $this->assertNotNull($user->fresh()->subscription_override_updated_at);
    }

    // ---------------------------------------------------------------
    // Duplicate and out-of-order delivery
    // ---------------------------------------------------------------

    /** @test */
    public function a_duplicate_dispute_event_changes_nothing_the_second_time()
    {
        $user = $this->coach();
        $this->payment($user, 'pi_only', now()->subDays(5)->toDateTimeString(), 30);

        $this->handler()->handle($this->dispute('pi_only', 'needs_response'), 'charge.dispute.created', now());
        $this->handler()->handle($this->dispute('pi_only', 'needs_response'), 'charge.dispute.created', now());

        $this->assertSame(1, PaymentDispute::where('stripe_dispute_id', 'dp_1')->count());
        $this->assertFalse($this->eligible($user));
    }

    /** @test */
    public function a_stale_created_event_cannot_reopen_a_closed_dispute()
    {
        $user = $this->coach();
        $this->payment($user, 'pi_only', now()->subDays(5)->toDateTimeString(), 30);

        $closedAt = now();
        $this->handler()->handle($this->dispute('pi_only', 'won'), 'charge.dispute.closed', $closedAt);
        $this->assertTrue($this->eligible($user));

        // Stripe redelivers the original opening event, late.
        $this->handler()->handle($this->dispute('pi_only', 'needs_response'), 'charge.dispute.created', $closedAt->copy()->subHour());

        $this->assertTrue($this->eligible($user), 'An out-of-order event must not undo a settled outcome.');
        $this->assertSame('won', PaymentDispute::where('stripe_dispute_id', 'dp_1')->first()->status);
    }

    /** @test */
    public function a_dispute_for_an_unknown_payment_is_recorded_but_harmless()
    {
        $this->handler()->handle($this->dispute('pi_never_seen', 'needs_response'), 'charge.dispute.created', now());

        $this->assertDatabaseHas('payment_disputes', [
            'stripe_dispute_id' => 'dp_1',
            'external_payment_reference' => 'pi_never_seen',
            'user_id' => null,
        ]);
    }

    /** @test */
    public function a_dispute_with_no_payment_intent_is_ignored_safely()
    {
        $this->handler()->handle(
            (object) ['id' => 'dp_orphan', 'status' => 'needs_response', 'payment_intent' => null],
            'charge.dispute.created',
            now()
        );

        $this->assertDatabaseMissing('payment_disputes', ['stripe_dispute_id' => 'dp_orphan']);
    }

    // ---------------------------------------------------------------
    // The refund bug this uncovered
    // ---------------------------------------------------------------

    /** @test */
    public function refunding_an_earlier_payment_no_longer_leaves_its_days_behind()
    {
        // Same cumulative-expiry hole as the dispute case: this is what the
        // existing refund path did wrong.
        $user = $this->coach();
        $this->payment($user, 'pi_a', now()->subDays(10)->toDateTimeString(), 30);
        $this->payment($user, 'pi_b', now()->subDays(5)->toDateTimeString(), 30, now()->addDays(50)->toDateTimeString());

        app(\App\Services\WordPressUserProvisioningService::class)->applyRefund('pi_a', true);

        $paidThrough = app(SubscriptionEntitlementCalculator::class)->paidThrough($user->fresh());

        $this->assertNotNull($paidThrough);
        $this->assertTrue(
            $paidThrough->lessThan(now()->addDays(26)),
            'A refunded payment must not keep contributing its days through a later renewal.'
        );
    }

    /** @test */
    public function a_partial_refund_still_leaves_access_alone_for_review()
    {
        $user = $this->coach();
        $this->payment($user, 'pi_only', now()->subDays(5)->toDateTimeString(), 30);

        app(\App\Services\WordPressUserProvisioningService::class)->applyRefund('pi_only', false);

        $this->assertTrue($this->eligible($user), 'A partial refund is a business decision, not an automatic revocation.');
    }
}
