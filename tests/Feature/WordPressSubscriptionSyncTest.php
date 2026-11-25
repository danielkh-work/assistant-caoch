<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WordPressSubscription;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class WordPressSubscriptionSyncTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.wordpress.sync_secret' => 'test-secret']);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'email' => 'coach@example.com',
            'name' => 'New Coach',
            'external_customer_id' => 'cus_123',
            'external_subscription_id' => 'sub_123',
            'plan' => 'pro-monthly',
            'status' => 'active',
            'payment_status' => 'paid',
            'starts_at' => '2026-01-01',
            'expires_at' => '2026-02-01',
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
    public function it_creates_a_new_approved_user_and_subscription()
    {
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
            'plan' => 'pro-monthly',
            'status' => 'active',
            'payment_status' => 'paid',
        ]);
    }

    /** @test */
    public function replaying_the_same_subscription_does_not_create_a_duplicate_user_or_row()
    {
        $this->sync($this->payload())->assertStatus(200);
        $this->sync($this->payload(['plan' => 'pro-annual']))->assertStatus(200);

        $this->assertEquals(1, User::where('email', 'coach@example.com')->count());
        $this->assertEquals(1, WordPressSubscription::where('external_subscription_id', 'sub_123')->count());
        $this->assertDatabaseHas('wordpress_subscriptions', [
            'external_subscription_id' => 'sub_123',
            'plan' => 'pro-annual',
        ]);
    }

    /** @test */
    public function a_pending_user_is_approved_by_a_verified_subscription()
    {
        $user = User::create([
            'name' => 'Already Signed Up',
            'email' => 'pending-coach@example.com',
            'password' => Hash::make('secret123'),
            'role' => 'head_coach',
            'status' => 'pending',
        ]);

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
        foreach (['rejected', 'inactive'] as $blockedStatus) {
            $user = User::create([
                'name' => 'Blocked Coach',
                'email' => "{$blockedStatus}-coach@example.com",
                'password' => Hash::make('secret123'),
                'role' => 'head_coach',
                'status' => $blockedStatus,
            ]);

            $this->sync($this->payload([
                'email' => "{$blockedStatus}-coach@example.com",
                'external_customer_id' => "cus-{$blockedStatus}",
                'external_subscription_id' => "sub-{$blockedStatus}",
            ]))->assertStatus(200);

            $this->assertEquals($blockedStatus, $user->fresh()->status);
        }
    }

    /** @test */
    public function it_links_an_existing_account_found_by_email_when_no_customer_id_is_linked_yet()
    {
        $user = User::create([
            'name' => 'Legacy Account',
            'email' => 'legacy@example.com',
            'password' => Hash::make('secret123'),
            'role' => 'head_coach',
            'status' => 'approved',
        ]);

        $this->sync($this->payload([
            'email' => 'legacy@example.com',
            'external_customer_id' => 'cus_789',
            'external_subscription_id' => 'sub_789',
        ]))->assertStatus(200);

        $this->assertEquals(1, User::where('email', 'legacy@example.com')->count());
        $this->assertEquals('cus_789', $user->fresh()->external_customer_id);
    }
}
