<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WordPressSubscription;
use App\Services\StripeService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Stripe\Customer;
use Stripe\Subscription;
use Tests\TestCase;

class WordPressSubscriptionSyncTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.wordpress.sync_secret' => 'test-secret']);
        // StripeService is constructor-injected into the controller, so the
        // container needs *some* key to build it even in tests that never
        // call a real Stripe method (StripeClient's constructor just
        // type-checks this; it makes no network call on its own).
        config(['services.stripe.secret' => 'sk_test_dummy_for_tests']);
    }

    private function fakeSubscription(array $overrides = []): Subscription
    {
        return Subscription::constructFrom(array_merge([
            'id' => 'sub_123',
            'object' => 'subscription',
            'customer' => 'cus_123',
            'status' => 'active',
            'current_period_start' => 1700000000,
            'current_period_end' => 1702592000,
            'items' => [
                'object' => 'list',
                'data' => [[
                    'id' => 'si_1',
                    'price' => ['id' => 'price_pro_monthly', 'nickname' => 'Pro Monthly'],
                ]],
            ],
            'latest_invoice' => ['id' => 'in_1', 'status' => 'paid'],
        ], $overrides));
    }

    private function fakeCustomer(string $id = 'cus_123', string $email = 'coach@example.com'): Customer
    {
        return Customer::constructFrom(['id' => $id, 'email' => $email]);
    }

    private function mockStripe(Subscription $subscription, ?Customer $customer = null): void
    {
        $this->mock(StripeService::class, function ($mock) use ($subscription, $customer) {
            $mock->shouldReceive('retrieveSubscription')->andReturn($subscription);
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
            'external_subscription_id' => 'sub_123',
        ], $overrides);
    }

    private function sync(array $payload, ?string $secret = 'test-secret')
    {
        $headers = $secret ? ['X-Integration-Secret' => $secret] : [];

        return $this->postJson('/api/integrations/wordpress/subscription', $payload, $headers);
    }

    /** @test */
    public function it_rejects_requests_without_the_shared_secret()
    {
        $this->sync($this->payload(), null)->assertStatus(401);
        $this->sync($this->payload(), 'wrong-secret')->assertStatus(401);

        $this->assertDatabaseMissing('users', ['email' => 'coach@example.com']);
    }

    /** @test */
    public function it_validates_the_payload()
    {
        $this->sync(['email' => 'not-an-email'])->assertStatus(422);
    }

    /** @test */
    public function it_rejects_a_subscription_that_does_not_belong_to_the_given_customer()
    {
        $this->mockStripe($this->fakeSubscription(['customer' => 'cus_someone_else']));

        $this->sync($this->payload())->assertStatus(422);
        $this->assertDatabaseMissing('users', ['email' => 'coach@example.com']);
    }

    /** @test */
    public function it_rejects_an_email_that_does_not_match_the_stripe_customer()
    {
        $this->mockStripe($this->fakeSubscription(), $this->fakeCustomer('cus_123', 'real-owner@example.com'));

        $this->sync($this->payload(['email' => 'attacker@example.com']))->assertStatus(422);
        $this->assertDatabaseMissing('users', ['email' => 'attacker@example.com']);
    }

    /** @test */
    public function it_creates_an_approved_user_when_stripe_confirms_an_active_paid_subscription()
    {
        $this->mockStripe($this->fakeSubscription(), $this->fakeCustomer());

        $response = $this->sync($this->payload());
        $response->assertStatus(200);

        $user = User::where('email', 'coach@example.com')->first();
        $this->assertNotNull($user);
        $this->assertEquals('approved', $user->status);
        $this->assertEquals('cus_123', $user->external_customer_id);
        $this->assertTrue($user->hasRole('head_coach'));

        $this->assertDatabaseHas('wordpress_subscriptions', [
            'user_id' => $user->id,
            'external_subscription_id' => 'sub_123',
            'plan' => 'Pro Monthly',
            'status' => 'active',
            'payment_status' => 'paid',
        ]);
    }

    /** @test */
    public function a_request_claiming_active_paid_cannot_fake_it_past_stripes_real_canceled_status()
    {
        // The request body carries no status fields at all anymore, but this
        // proves the point even so: what Stripe says, not what's claimed.
        $this->mockStripe($this->fakeSubscription(['status' => 'canceled']), $this->fakeCustomer());

        $this->sync($this->payload())->assertStatus(200);

        $user = User::where('email', 'coach@example.com')->first();
        $this->assertNotNull($user, 'the account should still be created');
        $this->assertEquals('pending', $user->status, 'but never approved from an ineligible Stripe subscription');
    }

    /** @test */
    public function it_supports_an_initial_password_only_for_a_brand_new_account()
    {
        $this->mockStripe($this->fakeSubscription(), $this->fakeCustomer());

        $this->sync($this->payload(['initial_password' => 'correct-horse-battery']))->assertStatus(200);

        $user = User::where('email', 'coach@example.com')->first();
        $this->assertTrue(Hash::check('correct-horse-battery', $user->password));
    }

    /** @test */
    public function an_initial_password_on_a_renewal_never_overwrites_the_existing_password()
    {
        $user = User::create([
            'name' => 'Existing',
            'email' => 'renewing@example.com',
            'password' => Hash::make('original-password'),
            'role' => 'head_coach',
            'status' => 'approved',
            'external_customer_id' => 'cus_123',
        ]);

        $this->mockStripe($this->fakeSubscription(), $this->fakeCustomer('cus_123', 'renewing@example.com'));

        $this->sync($this->payload([
            'email' => 'renewing@example.com',
            'initial_password' => 'attacker-supplied-password',
        ]))->assertStatus(200);

        $this->assertTrue(Hash::check('original-password', $user->fresh()->password));
    }

    /** @test */
    public function replaying_the_same_subscription_does_not_create_a_duplicate_user_or_row()
    {
        $annualSubscription = $this->fakeSubscription(['items' => [
            'object' => 'list',
            'data' => [['id' => 'si_1', 'price' => ['id' => 'price_pro_annual', 'nickname' => 'Pro Annual']]],
        ]]);

        $this->mock(StripeService::class, function ($mock) use ($annualSubscription) {
            $mock->shouldReceive('retrieveSubscription')->andReturn($this->fakeSubscription(), $annualSubscription);
            $mock->shouldReceive('retrieveCustomer')->andReturn($this->fakeCustomer());
        });

        $this->sync($this->payload())->assertStatus(200);
        $this->sync($this->payload())->assertStatus(200);

        $this->assertEquals(1, User::where('email', 'coach@example.com')->count());
        $this->assertEquals(1, WordPressSubscription::where('external_subscription_id', 'sub_123')->count());
        $this->assertDatabaseHas('wordpress_subscriptions', [
            'external_subscription_id' => 'sub_123',
            'plan' => 'Pro Annual',
        ]);
    }

    /** @test */
    public function a_pending_user_is_approved_by_a_verified_eligible_subscription()
    {
        $user = User::create([
            'name' => 'Already Signed Up',
            'email' => 'pending-coach@example.com',
            'password' => Hash::make('secret123'),
            'role' => 'head_coach',
            'status' => 'pending',
        ]);

        $this->mockStripe(
            $this->fakeSubscription(['id' => 'sub_456', 'customer' => 'cus_456']),
            $this->fakeCustomer('cus_456', 'pending-coach@example.com')
        );

        $this->sync($this->payload([
            'email' => 'pending-coach@example.com',
            'external_customer_id' => 'cus_456',
            'external_subscription_id' => 'sub_456',
        ]))->assertStatus(200);

        $this->assertEquals('approved', $user->fresh()->status);
        $this->assertEquals('cus_456', $user->fresh()->external_customer_id);
    }

    /** @test */
    public function it_does_not_silently_reapprove_a_rejected_or_inactive_user()
    {
        $statuses = ['rejected', 'inactive'];
        $users = [];

        foreach ($statuses as $blockedStatus) {
            $users[$blockedStatus] = User::create([
                'name' => 'Blocked Coach',
                'email' => "{$blockedStatus}-coach@example.com",
                'password' => Hash::make('secret123'),
                'role' => 'head_coach',
                'status' => $blockedStatus,
            ]);
        }

        $this->mock(StripeService::class, function ($mock) use ($statuses) {
            $mock->shouldReceive('retrieveSubscription')->andReturn(...array_map(
                fn ($s) => $this->fakeSubscription(['id' => "sub-{$s}", 'customer' => "cus-{$s}"]),
                $statuses
            ));
            $mock->shouldReceive('retrieveCustomer')->andReturn(...array_map(
                fn ($s) => $this->fakeCustomer("cus-{$s}", "{$s}-coach@example.com"),
                $statuses
            ));
        });

        foreach ($statuses as $blockedStatus) {
            $this->sync($this->payload([
                'email' => "{$blockedStatus}-coach@example.com",
                'external_customer_id' => "cus-{$blockedStatus}",
                'external_subscription_id' => "sub-{$blockedStatus}",
            ]))->assertStatus(200);

            $this->assertEquals($blockedStatus, $users[$blockedStatus]->fresh()->status);
        }
    }

    /** @test */
    public function an_approved_user_is_not_downgraded_by_a_subsequently_cancelled_subscription()
    {
        $user = User::create([
            'name' => 'Already Approved',
            'email' => 'approved-already@example.com',
            'password' => Hash::make('secret123'),
            'role' => 'head_coach',
            'status' => 'approved',
            'external_customer_id' => 'cus-approved-already',
        ]);

        $this->mockStripe(
            $this->fakeSubscription(['id' => 'sub-approved-already', 'customer' => 'cus-approved-already', 'status' => 'canceled']),
            $this->fakeCustomer('cus-approved-already', 'approved-already@example.com')
        );

        $this->sync($this->payload([
            'email' => 'approved-already@example.com',
            'external_customer_id' => 'cus-approved-already',
            'external_subscription_id' => 'sub-approved-already',
        ]))->assertStatus(200);

        $this->assertEquals('approved', $user->fresh()->status);
    }

    /** @test */
    public function an_unlinked_legacy_account_is_linked_by_email_on_first_subscription()
    {
        $existing = User::create([
            'name' => 'Legacy Account',
            'email' => 'legacy@example.com',
            'password' => Hash::make('secret123'),
            'role' => 'head_coach',
            'status' => 'pending',
        ]);

        $this->mockStripe(
            $this->fakeSubscription(['id' => 'sub_789', 'customer' => 'cus_789']),
            $this->fakeCustomer('cus_789', 'legacy@example.com')
        );

        $this->sync($this->payload([
            'email' => 'legacy@example.com',
            'external_customer_id' => 'cus_789',
            'external_subscription_id' => 'sub_789',
        ]))->assertStatus(200);

        $existing->refresh();
        $this->assertEquals('cus_789', $existing->external_customer_id);
        $this->assertEquals('approved', $existing->status);
        $this->assertEquals(1, User::where('email', 'legacy@example.com')->count());
    }

    /** @test */
    public function an_email_already_linked_to_a_different_stripe_customer_is_a_conflict_not_a_link()
    {
        $existing = User::create([
            'name' => 'Other Subscriber',
            'email' => 'contested@example.com',
            'password' => Hash::make('secret123'),
            'role' => 'head_coach',
            'status' => 'approved',
            'external_customer_id' => 'cus_original',
        ]);

        $this->mockStripe(
            $this->fakeSubscription(['id' => 'sub_contested', 'customer' => 'cus_new']),
            $this->fakeCustomer('cus_new', 'contested@example.com')
        );

        $this->sync($this->payload([
            'email' => 'contested@example.com',
            'external_customer_id' => 'cus_new',
            'external_subscription_id' => 'sub_contested',
        ]))->assertStatus(409);

        $this->assertEquals('cus_original', $existing->fresh()->external_customer_id);
        $this->assertEquals(1, User::where('email', 'contested@example.com')->count());
    }

    /** @test */
    public function it_rejects_a_stripe_customer_linked_to_a_non_head_coach_account_as_a_role_conflict()
    {
        $qb = User::create([
            'name' => 'QB Account',
            'email' => 'qb@example.com',
            'password' => Hash::make('secret123'),
            'role' => 'qb',
            'status' => 'approved',
            'external_customer_id' => 'cus_qb',
        ]);

        $this->mockStripe(
            $this->fakeSubscription(['id' => 'sub_qb', 'customer' => 'cus_qb']),
            $this->fakeCustomer('cus_qb', 'qb@example.com')
        );

        $this->sync($this->payload([
            'email' => 'qb@example.com',
            'external_customer_id' => 'cus_qb',
            'external_subscription_id' => 'sub_qb',
        ]))->assertStatus(409);

        $this->assertEquals('qb', $qb->fresh()->role);
    }

    /** @test */
    public function it_ignores_a_role_field_in_the_request_body()
    {
        $this->mockStripe($this->fakeSubscription(), $this->fakeCustomer());

        $this->sync(array_merge($this->payload(), ['role' => 'admin']))->assertStatus(200);

        $user = User::where('email', 'coach@example.com')->first();
        $this->assertEquals('head_coach', $user->role);
        $this->assertFalse($user->hasRole('admin'));
    }
}
