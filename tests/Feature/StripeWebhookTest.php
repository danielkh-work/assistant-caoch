<?php

namespace Tests\Feature;

use App\Models\StripeWebhookEvent;
use App\Models\User;
use App\Models\WordPressSubscription;
use App\Services\StripeService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Stripe\Customer;
use Stripe\Subscription;
use Tests\TestCase;

class StripeWebhookTest extends TestCase
{
    use DatabaseTransactions;

    private string $webhookSecret = 'whsec_test_secret';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.stripe.webhook_secret' => $this->webhookSecret]);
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

    private function eventPayload(string $type, array $object, int $created, string $eventId = 'evt_1'): string
    {
        return json_encode([
            'id' => $eventId,
            'object' => 'event',
            'type' => $type,
            'created' => $created,
            'data' => ['object' => $object],
        ]);
    }

    private function sign(string $payload, int $timestamp): string
    {
        $signature = hash_hmac('sha256', "{$timestamp}.{$payload}", $this->webhookSecret);

        return "t={$timestamp},v1={$signature}";
    }

    private function postWebhook(string $payload, ?string $signatureHeader): \Illuminate\Testing\TestResponse
    {
        $server = $this->transformHeadersToServerVars(array_filter([
            'Stripe-Signature' => $signatureHeader,
            'Content-Type' => 'application/json',
        ]));

        return $this->call('POST', '/api/integrations/stripe/webhook', [], [], [], $server, $payload);
    }

    /** @test */
    public function it_rejects_an_invalid_signature()
    {
        $payload = $this->eventPayload('customer.subscription.updated', ['id' => 'sub_123'], time());

        $this->postWebhook($payload, 'bogus-signature')->assertStatus(400);
        $this->postWebhook($payload, null)->assertStatus(400);

        $this->assertDatabaseMissing('stripe_webhook_events', ['stripe_event_id' => 'evt_1']);
    }

    /** @test */
    public function it_accepts_a_valid_signature_and_syncs_the_subscription()
    {
        $this->partialMock(StripeService::class, function ($mock) {
            $mock->shouldReceive('retrieveSubscription')->andReturn($this->fakeSubscription());
        });

        $now = time();
        $payload = $this->eventPayload('customer.subscription.updated', ['id' => 'sub_123'], $now);
        $signature = $this->sign($payload, $now);

        $this->postWebhook($payload, $signature)->assertStatus(200);

        $this->assertDatabaseHas('wordpress_subscriptions', [
            'external_subscription_id' => 'sub_123',
            'external_customer_id' => 'cus_123',
            'status' => 'active',
            'payment_status' => 'paid',
            'user_id' => null,
        ]);
        $this->assertDatabaseHas('stripe_webhook_events', ['stripe_event_id' => 'evt_1']);
    }

    /** @test */
    public function duplicate_webhook_events_are_processed_only_once()
    {
        $this->partialMock(StripeService::class, function ($mock) {
            $mock->shouldReceive('retrieveSubscription')->once()->andReturn($this->fakeSubscription());
        });

        $now = time();
        $payload = $this->eventPayload('customer.subscription.updated', ['id' => 'sub_123'], $now);
        $signature = $this->sign($payload, $now);

        $this->postWebhook($payload, $signature)->assertStatus(200);
        $this->postWebhook($payload, $signature)->assertStatus(200);

        $this->assertEquals(1, StripeWebhookEvent::where('stripe_event_id', 'evt_1')->count());
        $this->assertEquals(1, WordPressSubscription::where('external_subscription_id', 'sub_123')->count());
    }

    /** @test */
    public function an_out_of_order_stale_event_does_not_overwrite_a_newer_state()
    {
        $this->partialMock(StripeService::class, function ($mock) {
            $mock->shouldReceive('retrieveSubscription')->andReturn(
                $this->fakeSubscription(['id' => 'sub_stale', 'status' => 'active']),
                $this->fakeSubscription(['id' => 'sub_stale', 'status' => 'canceled'])
            );
        });

        $newer = time();
        $older = $newer - 3600;

        // Both deliveries are signed with "now" (time()) - that's what
        // Stripe's own signature tolerance check is about (was this HTTP
        // request made recently), which is unrelated to $older/$newer here:
        // those are the *event's own* `created` field, simulating a
        // business event that happened an hour ago being delivered late -
        // exactly the out-of-order case this test targets.

        // The newer (active) event arrives first...
        $newPayload = $this->eventPayload('customer.subscription.updated', ['id' => 'sub_stale'], $newer, 'evt_new');
        $this->postWebhook($newPayload, $this->sign($newPayload, time()))->assertStatus(200);

        // ...then a stale (canceled) event for an hour earlier arrives late.
        $oldPayload = $this->eventPayload('customer.subscription.updated', ['id' => 'sub_stale'], $older, 'evt_old');
        $this->postWebhook($oldPayload, $this->sign($oldPayload, time()))->assertStatus(200);

        $this->assertDatabaseHas('wordpress_subscriptions', [
            'external_subscription_id' => 'sub_stale',
            'status' => 'active',
        ]);
    }

    /** @test */
    public function webhook_arriving_before_registration_creates_a_userless_subscription_row_that_registration_later_links()
    {
        $this->partialMock(StripeService::class, function ($mock) {
            $mock->shouldReceive('retrieveSubscription')->andReturn(
                $this->fakeSubscription(['id' => 'sub_early', 'customer' => 'cus_early'])
            );
        });

        $now = time();
        $payload = $this->eventPayload('customer.subscription.updated', ['id' => 'sub_early'], $now, 'evt_early');
        $this->postWebhook($payload, $this->sign($payload, $now))->assertStatus(200);

        $this->assertDatabaseHas('wordpress_subscriptions', [
            'external_subscription_id' => 'sub_early',
            'user_id' => null,
            'status' => 'active',
        ]);

        // Registration request for the same subscription arrives afterwards.
        $this->partialMock(StripeService::class, function ($mock) {
            $mock->shouldReceive('retrieveSubscription')->andReturn(
                $this->fakeSubscription(['id' => 'sub_early', 'customer' => 'cus_early'])
            );
            $mock->shouldReceive('retrieveCustomer')->andReturn(
                Customer::constructFrom(['id' => 'cus_early', 'email' => 'webhook-first@example.com'])
            );
        });

        config(['services.wordpress.sync_secret' => 'test-secret']);
        $this->postJson('/api/integrations/wordpress/subscription', [
            'email' => 'webhook-first@example.com',
            'name' => 'Webhook First',
            'external_customer_id' => 'cus_early',
            'external_subscription_id' => 'sub_early',
        ], ['X-Integration-Secret' => 'test-secret'])->assertStatus(200);

        $user = User::where('email', 'webhook-first@example.com')->first();
        $this->assertNotNull($user);
        $this->assertEquals('approved', $user->status);
        $this->assertDatabaseHas('wordpress_subscriptions', [
            'external_subscription_id' => 'sub_early',
            'user_id' => $user->id,
        ]);
    }
}
