<?php

namespace Tests\Feature;

use App\Models\ProcessedStripePayment;
use App\Models\User;
use App\Models\UserStripeCustomer;
use App\Models\WordPressSubscription;
use App\Services\StripeService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Stripe\Customer;
use Stripe\PaymentIntent;
use Tests\TestCase;

/**
 * A returning buyer who reaches Stripe as a different Customer.
 *
 * Resolved by review, not automatically, and these pin down why. Nothing
 * in this flow verifies an email: Stripe does not verify customer emails,
 * WooCommerce copies the billing field the buyer typed. So a Stripe
 * Customer carrying the account's address proves no more than a
 * receipt_email does, and auto-linking on either would let anyone attach
 * their payment to anyone else's account.
 *
 * A Super Admin links the two after checking. From then on every payment
 * on that customer resolves to the right account by itself - one review
 * per customer, never a duplicate account.
 *
 * ORIGINAL HEADER BELOW (superseded)
 *
 * Somebody who buys once as a guest and again while signed in produces two
 * Stripe customer ids for one person. That used to be a 409 and a manual
 * ticket, which is wrong - it is the same customer, the same email, and a
 * genuine renewal.
 *
 * Linking them on a matching email alone would be worse than the 409
 * though: the email on a guest payment is whatever the payer typed at
 * checkout, so anyone could attach their payment to anyone else's account.
 * The rule these cover is the narrow one - link only when Stripe's own
 * Customer record carries the account's email.
 */
class ReturningCustomerLinkingTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.wordpress.sync_secret' => 'test-secret']);
        config(['services.stripe.secret' => 'sk_test_dummy']);
    }

    private function paymentIntent(array $overrides = []): PaymentIntent
    {
        return PaymentIntent::constructFrom(array_merge([
            'id' => 'pi_link_1',
            'object' => 'payment_intent',
            'status' => 'succeeded',
            'amount' => 12900,
            'currency' => 'cad',
            'customer' => 'cus_second',
            'receipt_email' => null,
            'latest_charge' => null,
        ], $overrides));
    }

    private function mockStripe(PaymentIntent $pi, ?Customer $customer): void
    {
        $this->mock(StripeService::class, function ($mock) use ($pi, $customer) {
            $mock->shouldReceive('retrievePaymentIntent')->andReturn($pi);
            if ($customer) {
                $mock->shouldReceive('retrieveCustomer')->andReturn($customer);
            }
        });
    }

    private function sync(array $payload)
    {
        return $this->postJson('/api/integrations/wordpress/subscription', $payload, [
            'X-Integration-Secret' => 'test-secret',
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'email' => 'returning@example.com',
            'name' => 'Returning Coach',
            'external_customer_id' => 'cus_second',
            'external_payment_reference' => 'pi_link_1',
            'plan' => 'monthly_starter',
        ], $overrides);
    }

    /**
     * The account the first purchase left behind: a guest checkout, so its
     * primary id is the synthetic one the WordPress plugin generates.
     */
    private function existingCustomer(string $primaryId = 'wcguest_abc123', ?string $expiresAt = null): User
    {
        $user = User::create([
            'name' => 'Returning Coach',
            'email' => 'returning@example.com',
            'password' => Hash::make('TheirOwnPassword123'),
            'role' => 'head_coach',
            'status' => 'approved',
            'external_customer_id' => $primaryId,
        ]);
        $user->assignRole('head_coach');

        WordPressSubscription::create([
            'user_id' => $user->id,
            'external_customer_id' => $primaryId,
            'external_payment_reference' => 'pi_first_purchase',
            'plan' => 'Monthly_starter',
            'plan_key' => 'monthly_starter',
            'payment_type' => 'payment_intent',
            'status' => 'active',
            'payment_status' => 'paid',
            'starts_at' => now()->subDays(20),
            'expires_at' => $expiresAt ? now()->parse($expiresAt) : now()->addDays(10),
            'last_paid_through_at' => $expiresAt ? now()->parse($expiresAt) : now()->addDays(10),
            'payment_amount' => 12900,
            'payment_currency' => 'cad',
        ]);

        return $user;
    }

    /** A Super Admin reviewing and linking, as they would in support. */
    private function linkByAdmin(string $customerId): void
    {
        $this->artisan('subscriptions:link-stripe-customer', [
            'user' => 'returning@example.com',
            'customer' => $customerId,
            '--force' => true,
        ]);
    }

    // ---------------------------------------------------------------
    // The fix
    // ---------------------------------------------------------------

    /** @test */
    public function a_second_stripe_customer_is_refused_until_a_human_reviews_it()
    {
        $existing = $this->existingCustomer();
        $this->mockStripe($this->paymentIntent(), Customer::constructFrom([
            'id' => 'cus_second',
            'email' => 'returning@example.com',
        ]));

        $response = $this->sync($this->payload());

        // A matching email on Stripe's Customer is NOT proof of ownership.
        $response->assertStatus(409);
        $this->assertDatabaseMissing('user_stripe_customers', ['external_customer_id' => 'cus_second']);
        $this->assertSame('wcguest_abc123', $existing->fresh()->external_customer_id);
    }

    /** @test */
    public function no_duplicate_account_is_created_by_the_refusal()
    {
        $this->existingCustomer();
        $this->mockStripe($this->paymentIntent(), Customer::constructFrom([
            'id' => 'cus_second', 'email' => 'returning@example.com',
        ]));

        $this->sync($this->payload())->assertStatus(409);

        $this->assertSame(1, User::where('email', 'returning@example.com')->count());
    }

    /** @test */
    public function once_an_admin_links_the_customer_the_renewal_goes_through()
    {
        $existing = $this->existingCustomer();

        $this->artisan('subscriptions:link-stripe-customer', [
            'user' => 'returning@example.com',
            'customer' => 'cus_second',
            '--force' => true,
        ])->assertExitCode(0);

        $this->mockStripe($this->paymentIntent(), Customer::constructFrom([
            'id' => 'cus_second', 'email' => 'returning@example.com',
        ]));

        $response = $this->sync($this->payload());

        $response->assertStatus(200);
        $response->assertJsonPath('data.user_id', $existing->id);
        $response->assertJsonPath('data.created', false);
        $this->assertSame(1, User::where('email', 'returning@example.com')->count());
    }

    /** @test */
    public function the_link_command_refuses_to_steal_a_customer_from_another_account()
    {
        $existing = $this->existingCustomer();
        $other = User::create([
            'name' => 'Someone Else', 'email' => 'other@example.com',
            'password' => Hash::make(Str::random(40)), 'role' => 'head_coach',
            'status' => 'approved', 'external_customer_id' => 'cus_taken',
        ]);

        $this->artisan('subscriptions:link-stripe-customer', [
            'user' => $existing->id, 'customer' => 'cus_taken', '--force' => true,
        ])->assertExitCode(1);

        $this->assertDatabaseMissing('user_stripe_customers', ['external_customer_id' => 'cus_taken']);
        $this->assertSame('cus_taken', $other->fresh()->external_customer_id);
    }

    /** @test */
    public function linking_preserves_the_password_role_and_primary_identity()
    {
        $existing = $this->existingCustomer();
        $this->linkByAdmin('cus_second');
        $originalHash = $existing->password;

        $this->mockStripe($this->paymentIntent(), Customer::constructFrom([
            'id' => 'cus_second', 'email' => 'returning@example.com',
        ]));

        $this->sync($this->payload())->assertStatus(200);

        $fresh = $existing->fresh();
        $this->assertSame($originalHash, $fresh->password, 'The password must not be touched.');
        $this->assertTrue(Hash::check('TheirOwnPassword123', $fresh->password));
        $this->assertSame('head_coach', $fresh->role);
        $this->assertTrue($fresh->hasRole('head_coach'));

        // The original identity stays primary, so existing history still
        // points at something real.
        $this->assertSame('wcguest_abc123', $fresh->external_customer_id);
    }

    /** @test */
    public function the_earlier_subscription_history_survives_linking()
    {
        $existing = $this->existingCustomer();
        $this->linkByAdmin('cus_second');
        $this->mockStripe($this->paymentIntent(), Customer::constructFrom([
            'id' => 'cus_second', 'email' => 'returning@example.com',
        ]));

        $this->sync($this->payload())->assertStatus(200);

        $this->assertDatabaseHas('wordpress_subscriptions', [
            'user_id' => $existing->id,
            'external_payment_reference' => 'pi_first_purchase',
        ]);
        $this->assertSame(2, WordPressSubscription::where('user_id', $existing->id)->count());
    }

    /** @test */
    public function an_early_renewal_through_a_new_customer_id_stacks_on_the_paid_through_date()
    {
        // 10 days left; a 30-day plan must land at ~40 days, not 30.
        $existing = $this->existingCustomer();
        $this->linkByAdmin('cus_second');
        $this->mockStripe($this->paymentIntent(), Customer::constructFrom([
            'id' => 'cus_second', 'email' => 'returning@example.com',
        ]));

        $this->sync($this->payload())->assertStatus(200);

        $renewal = WordPressSubscription::where('external_payment_reference', 'pi_link_1')->first();

        $this->assertNotNull($renewal);
        $this->assertTrue($renewal->expires_at->greaterThan(now()->addDays(39)));
        $this->assertTrue($renewal->expires_at->lessThan(now()->addDays(41)));
    }

    /** @test */
    public function a_later_purchase_on_the_linked_customer_finds_the_same_account()
    {
        $existing = $this->existingCustomer();
        $this->linkByAdmin('cus_second');

        $this->mockStripe(
            $this->paymentIntent(['id' => 'pi_third']),
            Customer::constructFrom(['id' => 'cus_second', 'email' => 'returning@example.com'])
        );

        $response = $this->sync($this->payload(['external_payment_reference' => 'pi_third']));

        $response->assertStatus(200);
        $response->assertJsonPath('data.user_id', $existing->id);
        $response->assertJsonPath('data.created', false);
        $this->assertSame(1, User::where('email', 'returning@example.com')->count());
    }

    // ---------------------------------------------------------------
    // What must still be refused
    // ---------------------------------------------------------------

    /** @test */
    public function a_payment_with_no_stripe_customer_cannot_claim_an_existing_account()
    {
        // The takeover case. receipt_email is whatever the payer typed, so
        // it can never be enough to attach a payment to someone else.
        $this->existingCustomer();

        $this->mockStripe(
            $this->paymentIntent(['customer' => null, 'receipt_email' => 'returning@example.com']),
            null
        );

        $response = $this->sync($this->payload(['external_customer_id' => 'wcguest_someone_else']));

        $response->assertStatus(409);
        $this->assertDatabaseMissing('user_stripe_customers', [
            'external_customer_id' => 'wcguest_someone_else',
        ]);
    }

    /** @test */
    public function a_stripe_customer_with_no_email_on_file_cannot_link()
    {
        // A Customer object proves nothing if Stripe holds no email for it.
        $this->existingCustomer();

        $this->mockStripe(
            $this->paymentIntent(),
            Customer::constructFrom(['id' => 'cus_second', 'email' => null])
        );

        $this->sync($this->payload())->assertStatus(409);
    }

    /** @test */
    public function a_stripe_customer_whose_email_differs_is_rejected_before_linking()
    {
        $this->existingCustomer();

        $this->mockStripe(
            $this->paymentIntent(),
            Customer::constructFrom(['id' => 'cus_second', 'email' => 'someone.else@example.com'])
        );

        $this->sync($this->payload())->assertStatus(422);
        $this->assertDatabaseMissing('user_stripe_customers', ['external_customer_id' => 'cus_second']);
    }

    /** @test */
    public function linking_still_refuses_an_account_that_is_not_a_head_coach()
    {
        $user = User::create([
            'name' => 'Assistant',
            'email' => 'returning@example.com',
            'password' => Hash::make(Str::random(40)),
            'role' => 'assistant_coach',
            'status' => 'approved',
            'external_customer_id' => 'wcguest_abc123',
        ]);
        $user->assignRole('assistant_coach');

        $this->mockStripe($this->paymentIntent(), Customer::constructFrom([
            'id' => 'cus_second', 'email' => 'returning@example.com',
        ]));

        $this->sync($this->payload())->assertStatus(409);
    }

    /** @test */
    public function the_amount_check_is_not_weakened_by_linking()
    {
        $this->existingCustomer();

        $this->mockStripe(
            $this->paymentIntent(['amount' => 9900]),
            Customer::constructFrom(['id' => 'cus_second', 'email' => 'returning@example.com'])
        );

        $this->sync($this->payload())->assertStatus(422);
        $this->assertDatabaseMissing('user_stripe_customers', ['external_customer_id' => 'cus_second']);
    }

    // ---------------------------------------------------------------
    // Idempotency
    // ---------------------------------------------------------------

    /** @test */
    public function replaying_the_linking_payment_grants_access_only_once()
    {
        $existing = $this->existingCustomer();
        $this->linkByAdmin('cus_second');
        $this->mockStripe($this->paymentIntent(), Customer::constructFrom([
            'id' => 'cus_second', 'email' => 'returning@example.com',
        ]));

        $this->sync($this->payload())->assertStatus(200);
        $afterFirst = WordPressSubscription::where('user_id', $existing->id)->orderByDesc('id')->first()->expires_at;

        $this->sync($this->payload())->assertStatus(200);
        $afterReplay = WordPressSubscription::where('user_id', $existing->id)->orderByDesc('id')->first()->expires_at;

        $this->assertEquals($afterFirst->timestamp, $afterReplay->timestamp, 'A replay must not extend access again.');
        $this->assertSame(1, ProcessedStripePayment::where('external_payment_reference', 'pi_link_1')->count());
        $this->assertSame(1, UserStripeCustomer::where('external_customer_id', 'cus_second')->count());
    }

    /** @test */
    public function linking_the_same_customer_twice_does_not_duplicate_the_row()
    {
        $existing = $this->existingCustomer();
        $this->linkByAdmin('cus_second');

        foreach (['pi_a', 'pi_b'] as $ref) {
            $this->mockStripe(
                $this->paymentIntent(['id' => $ref]),
                Customer::constructFrom(['id' => 'cus_second', 'email' => 'returning@example.com'])
            );
            $this->sync($this->payload(['external_payment_reference' => $ref]))->assertStatus(200);
        }

        $this->assertSame(1, UserStripeCustomer::where('external_customer_id', 'cus_second')->count());
        $this->assertSame(1, User::where('email', 'returning@example.com')->count());
    }

    /** @test */
    public function a_brand_new_buyer_is_unaffected_by_any_of_this()
    {
        $this->mockStripe($this->paymentIntent(['id' => 'pi_brand_new']), Customer::constructFrom([
            'id' => 'cus_second', 'email' => 'returning@example.com',
        ]));

        $response = $this->sync($this->payload(['external_payment_reference' => 'pi_brand_new']));

        $response->assertStatus(200);
        $response->assertJsonPath('data.created', true);

        $user = User::where('email', 'returning@example.com')->first();
        $this->assertSame('cus_second', $user->external_customer_id);
        // No link row needed - it is the primary id.
        $this->assertSame(0, UserStripeCustomer::where('user_id', $user->id)->count());
    }
}
