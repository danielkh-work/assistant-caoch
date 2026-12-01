<?php

namespace Tests\Feature;

use App\Jobs\SendPasswordSetupLink;
use App\Models\ProcessedStripePayment;
use App\Models\User;
use App\Notifications\PasswordSetupLink;
use App\Services\PasswordSetupLinkSender;
use App\Services\StripeService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Stripe\Customer;
use Stripe\PaymentIntent;
use Tests\TestCase;

/**
 * The password setup link a brand-new account receives after a verified
 * purchase.
 *
 * A WordPress buyer never chooses a dashboard password, so the account is
 * created with an unguessable random placeholder and the customer is emailed
 * a one-time link to set a real one. These cover the three things that can
 * go wrong with that: sending it to the wrong people (renewals), sending it
 * more than once, and claiming to have sent it when the mail never left.
 */
class PasswordSetupLinkTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.wordpress.sync_secret' => 'test-secret']);
        config(['services.stripe.secret' => 'sk_test_dummy_for_tests']);
    }

    private function fakePaymentIntent(array $overrides = []): PaymentIntent
    {
        return PaymentIntent::constructFrom(array_merge([
            'id' => 'pi_setup_1',
            'object' => 'payment_intent',
            'status' => 'succeeded',
            'amount' => 12900,
            'currency' => 'cad',
            'customer' => 'cus_setup_1',
            'receipt_email' => null,
            'latest_charge' => null,
        ], $overrides));
    }

    private function fakeCustomer(string $id = 'cus_setup_1', string $email = 'newcoach@example.com'): Customer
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
            'email' => 'newcoach@example.com',
            'name' => 'New Coach',
            'external_customer_id' => 'cus_setup_1',
            'external_payment_reference' => 'pi_setup_1',
            'plan' => 'monthly_starter',
        ], $overrides);
    }

    private function sync(array $payload)
    {
        return $this->postJson('/api/integrations/wordpress/subscription', $payload, [
            'X-Integration-Secret' => 'test-secret',
        ]);
    }

    // ---------------------------------------------------------------
    // New account creation + notification
    // ---------------------------------------------------------------

    /** @test */
    public function a_brand_new_account_is_emailed_a_password_setup_link()
    {
        Notification::fake();
        $this->mockStripe($this->fakePaymentIntent(), $this->fakeCustomer());

        $response = $this->sync($this->payload());

        $response->assertStatus(200);
        $response->assertJsonPath('data.created', true);
        $response->assertJsonPath('data.password_setup_sent', true);
        $response->assertJsonPath('data.status', 'approved');

        $user = User::where('email', 'newcoach@example.com')->first();
        $this->assertNotNull($user);

        Notification::assertSentTo($user, PasswordSetupLink::class);
        $this->assertNotNull($user->fresh()->password_setup_notified_at);
    }

    /** @test */
    public function the_emailed_link_points_at_the_frontend_and_states_its_limits()
    {
        config(['app.frontend_url' => 'https://staging.app.humandashboard.ca']);

        $user = $this->makeExistingUser('linkcheck@example.com');
        $token = Password::broker()->createToken($user);

        $mail = (new PasswordSetupLink($token))->toMail($user);

        // Into the Vue app, never the Blade admin reset page.
        $this->assertStringStartsWith('https://staging.app.humandashboard.ca/reset-password?', $mail->actionUrl);
        $this->assertStringContainsString('token=' . $token, $mail->actionUrl);
        $this->assertStringContainsString('linkcheck%40example.com', $mail->actionUrl);
        $this->assertStringNotContainsString('/password/reset/', $mail->actionUrl);

        $body = implode(' ', array_merge($mail->introLines, $mail->outroLines));
        $this->assertStringContainsString('60 minutes', $body);
        $this->assertStringContainsString('once', $body);
    }

    /** @test */
    public function the_account_is_never_given_a_guessable_password()
    {
        Notification::fake();
        $this->mockStripe($this->fakePaymentIntent(), $this->fakeCustomer());

        $this->sync($this->payload());

        $user = User::where('email', 'newcoach@example.com')->first();

        // Nothing the buyer, WordPress or an attacker could predict.
        $this->assertFalse(Hash::check('', $user->password));
        $this->assertFalse(Hash::check('password', $user->password));
        $this->assertFalse(Hash::check('newcoach@example.com', $user->password));
    }

    /** @test */
    public function an_account_created_from_an_unconfirmed_payment_is_not_invited_to_set_a_password_yet()
    {
        Notification::fake();
        $this->mockStripe(
            $this->fakePaymentIntent(['status' => 'requires_payment_method']),
            $this->fakeCustomer()
        );

        $response = $this->sync($this->payload());

        $response->assertStatus(200);
        $response->assertJsonPath('data.status', 'pending');
        $response->assertJsonPath('data.created', true);
        // The account exists but isn't usable yet, so inviting them to set a
        // password would be premature.
        $response->assertJsonPath('data.password_setup_sent', false);

        Notification::assertNothingSent();
    }

    // ---------------------------------------------------------------
    // Renewals must never trigger one
    // ---------------------------------------------------------------

    /** @test */
    public function a_renewal_for_an_existing_account_sends_no_password_email()
    {
        $existing = $this->makeExistingUser('newcoach@example.com', 'cus_setup_1');
        $originalHash = $existing->password;

        Notification::fake();
        $this->mockStripe(
            $this->fakePaymentIntent(['id' => 'pi_renewal_1']),
            $this->fakeCustomer()
        );

        $response = $this->sync($this->payload(['external_payment_reference' => 'pi_renewal_1']));

        $response->assertStatus(200);
        $response->assertJsonPath('data.created', false);
        $response->assertJsonPath('data.password_setup_sent', false);

        Notification::assertNothingSent();

        // Requirement 6, the part that actually matters to the customer.
        $this->assertSame($originalHash, $existing->fresh()->password);
        $this->assertSame('head_coach', $existing->fresh()->role);
    }

    /** @test */
    public function an_account_that_already_received_a_link_is_never_sent_another()
    {
        $user = $this->makeExistingUser('already@example.com');
        $user->forceFill(['password_setup_notified_at' => now()->subDay()])->save();

        Notification::fake();

        $outcome = app(PasswordSetupLinkSender::class)->send($user);

        $this->assertSame(PasswordSetupLinkSender::SKIPPED, $outcome);
        Notification::assertNothingSent();
    }

    // ---------------------------------------------------------------
    // Duplicate payment events
    // ---------------------------------------------------------------

    /** @test */
    public function replaying_the_same_payment_does_not_send_a_second_password_email()
    {
        Notification::fake();
        $this->mockStripe($this->fakePaymentIntent(), $this->fakeCustomer());

        $first = $this->sync($this->payload());
        $first->assertJsonPath('data.created', true);
        $first->assertJsonPath('data.password_setup_sent', true);

        // Exactly the same call again - WordPress retrying a request whose
        // response it never saw.
        $second = $this->sync($this->payload());
        $second->assertStatus(200);
        $second->assertJsonPath('data.created', false);
        $second->assertJsonPath('data.password_setup_sent', false);

        $user = User::where('email', 'newcoach@example.com')->first();
        Notification::assertSentToTimes($user, PasswordSetupLink::class, 1);
        $this->assertSame(1, ProcessedStripePayment::where('external_payment_reference', 'pi_setup_1')->count());
    }

    /** @test */
    public function the_sender_is_idempotent_even_when_called_directly_twice()
    {
        Notification::fake();
        $user = $this->makeExistingUser('twice@example.com');

        $sender = app(PasswordSetupLinkSender::class);

        $this->assertSame(PasswordSetupLinkSender::SENT, $sender->send($user));
        $this->assertSame(PasswordSetupLinkSender::SKIPPED, $sender->send($user->fresh()));

        Notification::assertSentToTimes($user, PasswordSetupLink::class, 1);
    }

    // ---------------------------------------------------------------
    // Mail failures
    // ---------------------------------------------------------------

    /** @test */
    public function a_mail_failure_does_not_roll_back_the_account_or_the_payment()
    {
        Queue::fake();
        $this->failMail();
        $this->mockStripe($this->fakePaymentIntent(), $this->fakeCustomer());

        $response = $this->sync($this->payload());

        // The purchase still succeeded. That is the whole point.
        $response->assertStatus(200);
        $response->assertJsonPath('data.created', true);
        $response->assertJsonPath('data.password_setup_sent', false);

        $user = User::where('email', 'newcoach@example.com')->first();
        $this->assertNotNull($user, 'The account must survive a mail failure.');
        $this->assertSame('approved', $user->status);

        $this->assertDatabaseHas('wordpress_subscriptions', [
            'user_id' => $user->id,
            'external_payment_reference' => 'pi_setup_1',
            'status' => 'active',
        ]);
    }

    /** @test */
    public function a_mail_failure_leaves_the_notified_marker_unset_so_a_retry_can_still_send()
    {
        Queue::fake();
        $this->failMail();
        $this->mockStripe($this->fakePaymentIntent(), $this->fakeCustomer());

        $this->sync($this->payload());

        $user = User::where('email', 'newcoach@example.com')->first();
        $this->assertNull(
            $user->password_setup_notified_at,
            'A failed send must not mark the account as notified, or the retry would skip it.'
        );
    }

    /** @test */
    public function a_mail_failure_queues_a_retry()
    {
        // Explicit: a retry is only dispatched where one can actually be
        // durable. On the `sync` connection it is deliberately skipped -
        // see a_mail_failure_on_a_sync_queue_does_not_break_the_provisioning_request.
        config(['queue.default' => 'database']);

        Queue::fake();
        $this->failMail();
        $this->mockStripe($this->fakePaymentIntent(), $this->fakeCustomer());

        $this->sync($this->payload());

        $user = User::where('email', 'newcoach@example.com')->first();

        Queue::assertPushed(SendPasswordSetupLink::class, function ($job) use ($user) {
            return $job->userId === $user->id;
        });
    }

    /** @test */
    public function a_successful_send_queues_no_retry()
    {
        Queue::fake();
        Notification::fake();
        $this->mockStripe($this->fakePaymentIntent(), $this->fakeCustomer());

        $this->sync($this->payload());

        Queue::assertNotPushed(SendPasswordSetupLink::class);
    }

    /** @test */
    public function the_retry_job_delivers_the_link_once_mail_recovers()
    {
        $user = $this->makeExistingUser('retry@example.com');

        Notification::fake();

        (new SendPasswordSetupLink($user->id))->handle(app(PasswordSetupLinkSender::class));

        Notification::assertSentTo($user, PasswordSetupLink::class);
        $this->assertNotNull($user->fresh()->password_setup_notified_at);
    }

    /** @test */
    public function the_retry_job_throws_while_mail_is_still_down_so_the_queue_backs_off()
    {
        $user = $this->makeExistingUser('stilldown@example.com');
        $this->failMail();

        $this->expectException(\RuntimeException::class);

        (new SendPasswordSetupLink($user->id))->handle(app(PasswordSetupLinkSender::class));
    }

    /** @test */
    public function the_retry_job_is_harmless_when_the_link_already_went_out()
    {
        $user = $this->makeExistingUser('alreadysent@example.com');
        $user->forceFill(['password_setup_notified_at' => now()])->save();

        Notification::fake();

        // Must not throw - "someone else already did it" is success, not
        // a failure the queue should retry.
        (new SendPasswordSetupLink($user->id))->handle(app(PasswordSetupLinkSender::class));

        Notification::assertNothingSent();
    }

    /** @test */
    public function the_retry_job_tolerates_a_deleted_user()
    {
        Notification::fake();

        (new SendPasswordSetupLink(999999999))->handle(app(PasswordSetupLinkSender::class));

        Notification::assertNothingSent();
    }

    // ---------------------------------------------------------------
    // Retry durability, and never breaking the request
    // ---------------------------------------------------------------

    /** @test */
    public function the_retry_is_persisted_to_a_real_queue_so_it_survives_the_request()
    {
        config(['queue.default' => 'database']);
        DB::table('jobs')->delete();

        $this->failMail();
        $this->mockStripe($this->fakePaymentIntent(), $this->fakeCustomer());

        $this->sync($this->payload())->assertStatus(200);

        $queued = DB::table('jobs')->get();

        $this->assertCount(1, $queued, 'The retry must be written to the jobs table, not just held in memory.');
        $this->assertStringContainsString(
            'SendPasswordSetupLink',
            $queued->first()->payload,
            'The persisted job must be the password setup retry.'
        );
    }

    /** @test */
    public function a_mail_failure_on_a_sync_queue_does_not_break_the_provisioning_request()
    {
        // The realistic misconfiguration: no worker, QUEUE_CONNECTION=sync.
        // Dispatching inline would run the retry, fail again against the
        // same dead mail server, and rethrow straight through the
        // controller - turning a succeeded payment into a 500.
        config(['queue.default' => 'sync']);

        $this->failMail();
        $this->mockStripe($this->fakePaymentIntent(), $this->fakeCustomer());

        $response = $this->sync($this->payload());

        $response->assertStatus(200);
        $response->assertJsonPath('data.created', true);
        $response->assertJsonPath('data.password_setup_sent', false);

        $user = User::where('email', 'newcoach@example.com')->first();
        $this->assertNotNull($user, 'The account must survive.');
        $this->assertSame('approved', $user->status);
    }

    /** @test */
    public function an_unreachable_queue_backend_does_not_break_the_provisioning_request()
    {
        config(['queue.default' => 'database', 'queue.connections.database.table' => 'no_such_jobs_table']);

        $this->failMail();
        $this->mockStripe($this->fakePaymentIntent(), $this->fakeCustomer());

        // Mail is down AND the queue is down. The payment still stands.
        $response = $this->sync($this->payload());

        $response->assertStatus(200);
        $response->assertJsonPath('data.password_setup_sent', false);
        $this->assertNotNull(User::where('email', 'newcoach@example.com')->first());
    }

    /** @test */
    public function the_retry_job_is_configured_to_keep_trying_with_backoff()
    {
        $job = new SendPasswordSetupLink(1);

        $this->assertSame(5, $job->tries);
        $this->assertSame([60, 300, 900, 3600], $job->backoff);
    }

    // ---------------------------------------------------------------
    // Token expiry and single use
    // ---------------------------------------------------------------

    /** @test */
    public function the_setup_token_can_only_be_used_once()
    {
        $user = $this->makeExistingUser('singleuse@example.com');
        $token = Password::broker()->createToken($user);

        $first = Password::reset(
            $this->resetPayload('singleuse@example.com', $token, 'FirstChoice123'),
            fn ($u, $password) => $u->forceFill(['password' => Hash::make($password)])->save()
        );

        $second = Password::reset(
            $this->resetPayload('singleuse@example.com', $token, 'SecondChoice456'),
            fn ($u, $password) => $u->forceFill(['password' => Hash::make($password)])->save()
        );

        $this->assertSame(Password::PASSWORD_RESET, $first);
        $this->assertSame(Password::INVALID_TOKEN, $second);

        // The first choice stuck; the replay changed nothing.
        $this->assertTrue(Hash::check('FirstChoice123', $user->fresh()->password));
    }

    /** @test */
    public function the_setup_token_expires_after_the_configured_window()
    {
        $user = $this->makeExistingUser('expiry@example.com');
        $token = Password::broker()->createToken($user);

        $minutes = (int) config('auth.passwords.' . config('auth.defaults.passwords') . '.expire');
        $this->assertSame(60, $minutes, 'This test assumes the documented 60-minute window.');

        DB::table('password_reset_tokens')
            ->where('email', 'expiry@example.com')
            ->update(['created_at' => now()->subMinutes($minutes + 1)]);

        $status = Password::reset(
            $this->resetPayload('expiry@example.com', $token, 'TooLateNow123'),
            fn ($u, $password) => $u->forceFill(['password' => Hash::make($password)])->save()
        );

        $this->assertSame(Password::INVALID_TOKEN, $status);
        $this->assertFalse(Hash::check('TooLateNow123', $user->fresh()->password));
    }

    /** @test */
    public function a_token_just_inside_the_window_still_works()
    {
        $user = $this->makeExistingUser('justintime@example.com');
        $token = Password::broker()->createToken($user);

        DB::table('password_reset_tokens')
            ->where('email', 'justintime@example.com')
            ->update(['created_at' => now()->subMinutes(59)]);

        $status = Password::reset(
            $this->resetPayload('justintime@example.com', $token, 'JustInTime123'),
            fn ($u, $password) => $u->forceFill(['password' => Hash::make($password)])->save()
        );

        $this->assertSame(Password::PASSWORD_RESET, $status);
        $this->assertTrue(Hash::check('JustInTime123', $user->fresh()->password));
    }

    /** @test */
    public function the_token_is_not_stored_in_the_clear()
    {
        $user = $this->makeExistingUser('hashed@example.com');
        $token = Password::broker()->createToken($user);

        $stored = DB::table('password_reset_tokens')->where('email', 'hashed@example.com')->value('token');

        $this->assertNotSame($token, $stored, 'A readable token in the database would be a usable credential.');
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function makeExistingUser(string $email, ?string $customerId = null): User
    {
        $user = User::create([
            'name' => 'Existing Coach',
            'email' => $email,
            'password' => Hash::make(Str::random(40)),
            'role' => 'head_coach',
            'status' => 'approved',
            'external_customer_id' => $customerId,
        ]);
        $user->assignRole('head_coach');

        return $user;
    }

    /**
     * @return array<string, string>
     */
    private function resetPayload(string $email, string $token, string $password): array
    {
        return [
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $password,
            'token' => $token,
        ];
    }

    /**
     * Make mail blow up the way a down or misconfigured SMTP host does.
     *
     * Breaking the container binding the mail channel resolves, rather than
     * mocking the Mail facade, because that is what actually sits in the
     * notification send path - the failure surfaces from inside
     * $user->notify(), which is exactly the point being tested.
     */
    private function failMail(): void
    {
        $explode = function () {
            throw new \RuntimeException('SMTP connection could not be established.');
        };

        $this->app->bind(\Illuminate\Contracts\Mail\Factory::class, $explode);
        $this->app->bind('mailer', $explode);
    }
}
