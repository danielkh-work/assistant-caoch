<?php

namespace Tests\Feature;

use App\Models\ProcessedStripePayment;
use App\Models\User;
use App\Models\WordPressSubscription;
use App\Services\StripeService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Stripe\Customer;
use Stripe\PaymentIntent;
use Tests\TestCase;

/**
 * WooCommerce Stripe Gateway, without WooCommerce Subscriptions, creates a
 * one-time PaymentIntent per order - never a Stripe Subscription. This is the
 * PaymentIntent-mode counterpart to WordPressSubscriptionSyncTest, exercising
 * the branch auto-selected when external_subscription_id is absent.
 */
class WordPressPaymentIntentSyncTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.wordpress.sync_secret' => 'test-secret']);
        config(['services.stripe.secret' => 'sk_test_dummy_for_tests']);
        // Simulates real prices being confirmed and configured - every test
        // payment below is priced to match "monthly" exactly unless a test
        // is specifically about a price/plan mismatch.
        config(['subscription_plans.plans' => [
            'monthly' => ['duration_days' => 30, 'amount' => 2500, 'currency' => 'usd'],
            'annual' => ['duration_days' => 365, 'amount' => 25000, 'currency' => 'usd'],
        ]]);
    }

    private function fakePaymentIntent(array $overrides = []): PaymentIntent
    {
        return PaymentIntent::constructFrom(array_merge([
            'id' => 'pi_123',
            'object' => 'payment_intent',
            'status' => 'succeeded',
            'amount' => 2500,
            'currency' => 'usd',
            'customer' => 'cus_123',
            'receipt_email' => null,
            'latest_charge' => null,
        ], $overrides));
    }

    private function fakeCustomer(string $id = 'cus_123', string $email = 'coach@example.com'): Customer
    {
        return Customer::constructFrom(['id' => $id, 'email' => $email]);
    }

    private function mockStripe(PaymentIntent $paymentIntent, ?Customer $customer = null): void
    {
        $this->mock(StripeService::class, function ($mock) use ($paymentIntent, $customer) {
            $mock->shouldReceive('retrievePaymentIntent')->andReturn($paymentIntent);
            if ($customer) {
                $mock->shouldReceive('retrieveCustomer')->andReturn($customer);
            }
        });
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'email' => 'coach@example.com',
            'name' => 'New Coach',
            'external_customer_id' => 'cus_123',
            'external_payment_reference' => 'pi_123',
            'plan' => 'monthly',
        ], $overrides);
    }

    private function sync(array $payload)
    {
        return $this->postJson('/api/integrations/wordpress/subscription', $payload, [
            'X-Integration-Secret' => 'test-secret',
        ]);
    }

    /** @test */
    public function it_creates_an_approved_head_coach_from_a_verified_succeeded_payment()
    {
        $this->mockStripe($this->fakePaymentIntent(), $this->fakeCustomer());

        $response = $this->sync($this->payload());
        $response->assertStatus(200);

        $user = User::where('email', 'coach@example.com')->first();
        $this->assertNotNull($user);
        $this->assertEquals('approved', $user->status);
        $this->assertEquals('head_coach', $user->role);
        $this->assertTrue($user->hasRole('head_coach'));

        $this->assertDatabaseHas('wordpress_subscriptions', [
            'user_id' => $user->id,
            'external_payment_reference' => 'pi_123',
            'plan_key' => 'monthly',
            'payment_type' => 'payment_intent',
            'status' => 'active',
            'payment_status' => 'paid',
            'payment_amount' => 2500,
            'payment_currency' => 'usd',
        ]);

        $row = WordPressSubscription::where('external_payment_reference', 'pi_123')->first();
        $this->assertTrue($row->expires_at->greaterThan(now()->addDays(29)));
        $this->assertTrue($row->expires_at->lessThan(now()->addDays(31)));
    }

    /** @test */
    public function an_unconfigured_plan_is_rejected_without_creating_an_account()
    {
        $this->mockStripe($this->fakePaymentIntent(), $this->fakeCustomer());

        $response = $this->sync($this->payload(['plan' => 'popular']));

        $response->assertStatus(422);
        $this->assertDatabaseMissing('users', ['email' => 'coach@example.com']);
    }

    /** @test */
    public function a_failed_payment_creates_the_account_pending_not_approved()
    {
        $this->mockStripe($this->fakePaymentIntent(['status' => 'requires_payment_method']), $this->fakeCustomer());

        $response = $this->sync($this->payload());
        $response->assertStatus(200);

        $user = User::where('email', 'coach@example.com')->first();
        $this->assertEquals('pending', $user->status);

        $this->assertDatabaseHas('wordpress_subscriptions', [
            'external_payment_reference' => 'pi_123',
            'status' => 'failed',
            'payment_status' => 'failed',
        ]);
        $row = WordPressSubscription::where('external_payment_reference', 'pi_123')->first();
        $this->assertNull($row->expires_at);
    }

    /** @test */
    public function the_payment_does_not_belong_to_the_given_customer_is_rejected()
    {
        $this->mockStripe($this->fakePaymentIntent(['customer' => 'cus_someone_else']));

        $response = $this->sync($this->payload());

        $response->assertStatus(422)->assertJsonFragment(['message' => 'The payment does not belong to the given customer.']);
    }

    /** @test */
    public function the_email_does_not_match_the_stripe_customer_is_rejected()
    {
        $this->mockStripe($this->fakePaymentIntent(), $this->fakeCustomer('cus_123', 'someone-else@example.com'));

        $response = $this->sync($this->payload());

        $response->assertStatus(422)->assertJsonFragment(['message' => 'The email does not match the Stripe customer on file.']);
    }

    /** @test */
    public function a_guest_checkout_with_no_stripe_customer_falls_back_to_receipt_email()
    {
        $this->mockStripe($this->fakePaymentIntent(['customer' => null, 'receipt_email' => 'coach@example.com']));

        $response = $this->sync($this->payload(['external_customer_id' => 'cus_unverified_guest']));

        $response->assertStatus(200);
        $this->assertDatabaseHas('users', ['email' => 'coach@example.com', 'status' => 'approved']);
    }

    /** @test */
    public function a_guest_checkout_with_a_mismatched_receipt_email_is_rejected()
    {
        $this->mockStripe($this->fakePaymentIntent(['customer' => null, 'receipt_email' => 'attacker@example.com']));

        $response = $this->sync($this->payload(['external_customer_id' => 'cus_unverified_guest']));

        $response->assertStatus(422)->assertJsonFragment(['message' => 'The email does not match the payment on file.']);
    }

    /** @test */
    public function a_payment_with_no_verifiable_identity_at_all_is_rejected()
    {
        $this->mockStripe($this->fakePaymentIntent(['customer' => null, 'receipt_email' => null]));

        $response = $this->sync($this->payload(['external_customer_id' => 'cus_unverified_guest']));

        $response->assertStatus(422);
        $this->assertDatabaseMissing('users', ['email' => 'coach@example.com']);
    }

    /** @test */
    public function replaying_the_same_payment_reference_does_not_grant_access_twice()
    {
        $this->mockStripe($this->fakePaymentIntent(), $this->fakeCustomer());

        $this->sync($this->payload())->assertStatus(200);
        $this->sync($this->payload())->assertStatus(200);

        $this->assertEquals(1, User::where('email', 'coach@example.com')->count());
        $this->assertEquals(1, WordPressSubscription::where('external_payment_reference', 'pi_123')->count());
        $this->assertEquals(1, ProcessedStripePayment::where('external_payment_reference', 'pi_123')->count());
    }

    /** @test */
    public function a_renewal_payment_extends_access_without_touching_password_role_or_existing_data()
    {
        $this->mockStripe($this->fakePaymentIntent(), $this->fakeCustomer());
        $this->sync($this->payload(['initial_password' => 'original-password-123']))->assertStatus(200);

        $user = User::where('email', 'coach@example.com')->first();
        $firstRow = WordPressSubscription::where('external_payment_reference', 'pi_123')->first();

        // A real renewal happens days/weeks later, not milliseconds later -
        // travel forward so the two addDays(30) calls land on genuinely
        // different timestamps, not just to dodge a same-second rounding tie.
        $this->travel(5)->days();

        $this->mockStripe($this->fakePaymentIntent(['id' => 'pi_456']), $this->fakeCustomer());
        $this->sync($this->payload([
            'external_payment_reference' => 'pi_456',
            'initial_password' => 'attacker-supplied-password',
        ]))->assertStatus(200);

        $user->refresh();
        $this->assertTrue(Hash::check('original-password-123', $user->password), 'password must not change on renewal');
        $this->assertEquals('head_coach', $user->role);
        $this->assertEquals('approved', $user->status);

        // Append-only: a second row for the second payment, not an update
        // to the first - SubscriptionEligibilityService's max() across rows
        // is what makes the net effect "extended".
        $this->assertEquals(2, WordPressSubscription::where('user_id', $user->id)->count());
        $secondRow = WordPressSubscription::where('external_payment_reference', 'pi_456')->first();
        $this->assertTrue($secondRow->expires_at->greaterThan($firstRow->expires_at));
    }

    /** @test */
    public function an_email_already_linked_to_a_different_customer_is_a_conflict_not_a_takeover()
    {
        $existing = User::create([
            'name' => 'Existing',
            'email' => 'coach@example.com',
            'password' => Hash::make('secret123'),
            'role' => 'head_coach',
            'status' => 'approved',
            'external_customer_id' => 'cus_original',
        ]);

        $this->mockStripe($this->fakePaymentIntent(['customer' => 'cus_attacker']), $this->fakeCustomer('cus_attacker', 'coach@example.com'));

        $response = $this->sync($this->payload(['external_customer_id' => 'cus_attacker']));

        $response->assertStatus(409);
        $this->assertEquals('cus_original', $existing->fresh()->external_customer_id);
    }

    /**
     * The core protection: the claimed plan name means nothing on its own -
     * a cheaper real payment must never activate a pricier/longer plan just
     * because the payload says so.
     */
    /** @test */
    public function a_cheaper_payment_cannot_activate_a_more_expensive_or_longer_plan()
    {
        // Really paid the $25 monthly price, but claims the $250 annual plan.
        $this->mockStripe($this->fakePaymentIntent(['amount' => 2500, 'currency' => 'usd']), $this->fakeCustomer());

        $response = $this->sync($this->payload(['plan' => 'annual']));

        $response->assertStatus(422)->assertJsonFragment(['message' => 'The verified payment amount/currency does not match the "annual" plan\'s expected price.']);
        $this->assertDatabaseMissing('users', ['email' => 'coach@example.com']);
    }

    /** @test */
    public function an_amount_even_one_cent_short_of_the_plans_price_is_rejected()
    {
        $this->mockStripe($this->fakePaymentIntent(['amount' => 2499]), $this->fakeCustomer());

        $response = $this->sync($this->payload());

        $response->assertStatus(422);
        $this->assertDatabaseMissing('users', ['email' => 'coach@example.com']);
    }

    /** @test */
    public function a_currency_mismatch_is_rejected_even_with_the_right_amount()
    {
        $this->mockStripe($this->fakePaymentIntent(['amount' => 2500, 'currency' => 'eur']), $this->fakeCustomer());

        $response = $this->sync($this->payload());

        $response->assertStatus(422);
        $this->assertDatabaseMissing('users', ['email' => 'coach@example.com']);
    }

    /** @test */
    public function a_plan_with_duration_but_no_configured_price_is_rejected_not_allowed_through_unchecked()
    {
        config(['subscription_plans.plans.monthly' => ['duration_days' => 30, 'amount' => null, 'currency' => null]]);
        $this->mockStripe($this->fakePaymentIntent(), $this->fakeCustomer());

        $response = $this->sync($this->payload());

        $response->assertStatus(422);
        $this->assertDatabaseMissing('users', ['email' => 'coach@example.com']);
    }

    /** @test */
    public function a_popular_plan_remains_unconfigured_and_rejected()
    {
        $this->mockStripe($this->fakePaymentIntent(), $this->fakeCustomer());

        $response = $this->sync($this->payload(['plan' => 'popular']));

        $response->assertStatus(422);
        $this->assertDatabaseMissing('users', ['email' => 'coach@example.com']);
    }

    /**
     * The early-renewal bug this phase fixed: renewing a few days before the
     * current period ends must stack the new period on top of the time
     * already paid for, not discard it by computing from now() instead.
     */
    /** @test */
    public function an_early_renewal_extends_from_the_current_paid_through_date_not_from_today()
    {
        $this->mockStripe($this->fakePaymentIntent(), $this->fakeCustomer());
        $this->sync($this->payload())->assertStatus(200);

        $firstRow = WordPressSubscription::where('external_payment_reference', 'pi_123')->first();
        $originalExpiry = $firstRow->expires_at->copy();
        $this->assertTrue($originalExpiry->greaterThan(now()->addDays(25)));

        // Renews immediately (same moment), well before the 30-day period
        // ends - a naive now()+30 would net LESS total access than waiting,
        // which is the exact bug being guarded against here.
        $this->mockStripe($this->fakePaymentIntent(['id' => 'pi_456']), $this->fakeCustomer());
        $this->sync($this->payload(['external_payment_reference' => 'pi_456']))->assertStatus(200);

        $secondRow = WordPressSubscription::where('external_payment_reference', 'pi_456')->first();

        // Correct: original_expiry (~30 days out) + another 30 days = ~60
        // days out, not ~30 days out (which is what now()+30 would give).
        $this->assertTrue($secondRow->expires_at->greaterThan($originalExpiry->copy()->addDays(29)));
        $this->assertTrue($secondRow->expires_at->lessThan($originalExpiry->copy()->addDays(31)));
    }

    /** @test */
    public function a_renewal_after_the_grant_has_already_lapsed_starts_fresh_from_today_not_from_the_past()
    {
        $this->mockStripe($this->fakePaymentIntent(), $this->fakeCustomer());
        $this->sync($this->payload())->assertStatus(200);

        // Jump well past the first grant's expiry before renewing.
        $this->travel(40)->days();

        $this->mockStripe($this->fakePaymentIntent(['id' => 'pi_456']), $this->fakeCustomer());
        $this->sync($this->payload(['external_payment_reference' => 'pi_456']))->assertStatus(200);

        $secondRow = WordPressSubscription::where('external_payment_reference', 'pi_456')->first();

        $this->assertTrue($secondRow->expires_at->greaterThan(now()->addDays(29)));
        $this->assertTrue($secondRow->expires_at->lessThan(now()->addDays(31)));
    }
}
