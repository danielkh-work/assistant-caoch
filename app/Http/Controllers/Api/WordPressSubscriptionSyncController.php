<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ProvisioningConflictException;
use App\Http\Controllers\Controller;
use App\Http\Responses\BaseResponse;
use App\Jobs\SendPasswordSetupLink;
use App\Models\User;
use App\Services\PasswordSetupLinkSender;
use App\Services\StripePaymentVerifier;
use App\Services\StripeService;
use App\Services\StripeSubscriptionResolver;
use App\Services\WordPressUserProvisioningService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\ApiErrorException;

/**
 * Receives a registration request from the WordPress server after a
 * purchase and provisions (or updates) the matching dashboard account.
 * Sits behind VerifyWordPressSyncSecret + rate limiting (see routes/api.php).
 *
 * Deliberately does NOT trust any status/payment_status the request body
 * might send - every eligibility decision comes from an independent,
 * same-request fetch of the real Subscription (and Customer, for an email
 * cross-check) from Stripe. See WordPressUserProvisioningService's class
 * doc and StripeSubscriptionResolver for what "eligible" means.
 *
 * Two request shapes, auto-detected by which id is present:
 *  - external_subscription_id present -> Subscription mode (original Stripe
 *    Subscriptions-based flow, unchanged).
 *  - external_subscription_id absent, external_payment_reference + plan
 *    present -> PaymentIntent mode, for WooCommerce Stripe Gateway's actual
 *    setup (simple/virtual products, no WooCommerce Subscriptions plugin -
 *    see StripePaymentVerifier's class doc for why this needed its own path
 *    entirely rather than reusing the Subscription resolver).
 */
class WordPressSubscriptionSyncController extends Controller
{
    public function __construct(
        private StripeService $stripe,
        private StripeSubscriptionResolver $resolver,
        private StripePaymentVerifier $paymentVerifier,
        private WordPressUserProvisioningService $provisioning,
        private PasswordSetupLinkSender $setupLinkSender,
    ) {
    }

    /**
     * Email a brand-new account its password setup link, and report back
     * honestly whether that actually happened.
     *
     * Runs here rather than inside WordPressUserProvisioningService for one
     * reason: by the time this is called the provisioning transaction has
     * already committed. Sending from inside it would mean a mail failure
     * could roll back a payment Stripe has already taken, and would email a
     * link for an account that then ceased to exist.
     *
     * Nothing in here can fail the request. The purchase succeeded and the
     * account exists; an undeliverable welcome email is a smaller problem
     * than a 500 that makes WordPress retry the whole provisioning call.
     *
     * @return array{created: bool, password_setup_sent: bool}
     */
    private function provisionPasswordSetup(User $user): array
    {
        $created = $this->provisioning->createdUserOnLastCall();

        if (! $created) {
            // A renewal, or any other call that found an account that was
            // already there. Its password, role and data are left alone -
            // and it must never receive an unexpected "set your password"
            // email.
            return ['created' => false, 'password_setup_sent' => false];
        }

        // An account created from a payment Stripe has not confirmed is
        // 'pending', not usable yet, so inviting someone to set a password
        // for it would be premature. They get the link from "Forgot
        // password" once the webhook approves them.
        if ($user->status !== 'approved') {
            return ['created' => true, 'password_setup_sent' => false];
        }

        $outcome = $this->setupLinkSender->send($user);

        if ($outcome === PasswordSetupLinkSender::FAILED) {
            // Reporting password_setup_sent = false is the point of the
            // field: WordPress must not tell a customer to check an inbox
            // nothing was delivered to.
            $this->queuePasswordSetupRetry($user);
        }

        return [
            'created' => true,
            'password_setup_sent' => $outcome === PasswordSetupLinkSender::SENT,
        ];
    }

    /**
     * Hand the failed send to the queue, without ever letting that attempt
     * become the thing that breaks the request.
     *
     * Two ways dispatching can bite, both of which would turn a succeeded
     * payment into a 500 and make WordPress retry the whole provisioning
     * call:
     *
     *  - On the `sync` connection there is no queue at all: dispatch runs
     *    the job inline, it fails again against the same dead mail server,
     *    and SyncQueue rethrows straight through this controller. So on
     *    sync we deliberately do not dispatch - an inline "retry" is not a
     *    retry, it is the same failure twice plus the latency of a second
     *    SMTP timeout. It is logged loudly instead, because it means the
     *    environment has no durable retry and someone should fix that.
     *  - Any other connection can still throw if the backend itself is
     *    unreachable (queue table missing, Redis down), hence the catch.
     */
    private function queuePasswordSetupRetry(User $user): void
    {
        try {
            if (config('queue.default') === 'sync') {
                Log::warning('Password setup email failed and QUEUE_CONNECTION=sync, so no durable retry is possible. The customer must use "Forgot password". Configure a real queue connection and a running worker.', [
                    'user_id' => $user->id,
                ]);

                return;
            }

            SendPasswordSetupLink::dispatch($user->id);
        } catch (\Throwable $e) {
            Log::error('Could not queue the password setup retry; the account stands and the customer can use "Forgot password".', [
                'user_id' => $user->id,
                'exception' => $e->getMessage(),
            ]);
        }
    }

    public function sync(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|email|max:255',
            'name' => 'required|string|max:255',
            'external_customer_id' => 'required|string|max:255',
            'external_subscription_id' => 'nullable|string|max:255',
            'external_payment_reference' => 'nullable|string|max:255',
            'plan' => 'nullable|string|max:255',
            // Only ever used the moment the account is first created - see
            // WordPressUserProvisioningService::choosePasswordHash(). HTTPS
            // is assumed to be enforced in front of this endpoint (by the
            // web server / load balancer), not re-checked here.
            'initial_password' => 'nullable|string|min:8|max:255',
        ]);

        // filled(), not just isset()/??: a client that sends
        // external_subscription_id as an explicit null (present, but empty)
        // must still fall through to PaymentIntent mode, not silently skip
        // the plan/payment_reference requirement below.
        if (filled($validated['external_subscription_id'] ?? null)) {
            return $this->syncSubscription($validated);
        }

        $request->validate([
            'external_payment_reference' => 'required|string|max:255',
            'plan' => 'required|string|max:255',
        ]);

        return $this->syncPayment($validated);
    }

    private function syncSubscription(array $validated)
    {
        try {
            $subscription = $this->stripe->retrieveSubscription($validated['external_subscription_id']);
        } catch (ApiErrorException $e) {
            return new BaseResponse(422, 422, 'Could not retrieve this subscription from Stripe.');
        }

        $subscriptionCustomerId = is_string($subscription->customer)
            ? $subscription->customer
            : ($subscription->customer->id ?? null);

        if ($subscriptionCustomerId !== $validated['external_customer_id']) {
            return new BaseResponse(422, 422, 'The subscription does not belong to the given customer.');
        }

        try {
            $customer = $this->stripe->retrieveCustomer($validated['external_customer_id']);
        } catch (ApiErrorException $e) {
            return new BaseResponse(422, 422, 'Could not retrieve this customer from Stripe.');
        }

        if ($customer->email && strcasecmp($customer->email, $validated['email']) !== 0) {
            return new BaseResponse(422, 422, 'The email does not match the Stripe customer on file.');
        }

        $validated['identity_verified_via'] = $customer->email
            ? \App\Models\UserStripeCustomer::VERIFIED_VIA_STRIPE_CUSTOMER
            : \App\Models\UserStripeCustomer::VERIFIED_VIA_MANUAL;

        $snapshot = $this->resolver->resolve($subscription);

        try {
            $user = $this->provisioning->provision($validated, $snapshot);
        } catch (ProvisioningConflictException $e) {
            return new BaseResponse(409, 409, $e->getMessage());
        }

        $setup = $this->provisionPasswordSetup($user);

        return new BaseResponse(
            STATUS_CODE_OK,
            STATUS_CODE_OK,
            'Subscription synced',
            [
                'user_id' => $user->id,
                'email' => $user->email,
                'status' => $user->status,
                'created' => $setup['created'],
                'password_setup_sent' => $setup['password_setup_sent'],
            ]
        );
    }

    private function syncPayment(array $validated)
    {
        $plan = config('subscription_plans.plans')[$validated['plan']] ?? null;

        // Fail closed, not just on an unknown plan key but on one that's
        // listed without a real price yet (see config/subscription_plans.php) -
        // a plan with no configured amount/currency can never be safely
        // verified, so it must never be treated as "no check needed".
        if (! $plan || $plan['duration_days'] === null || $plan['amount'] === null || ! $plan['currency']) {
            return new BaseResponse(422, 422, "The plan \"{$validated['plan']}\" is not yet configured on the dashboard. Contact the dashboard team before launching it.");
        }

        try {
            $paymentIntent = $this->stripe->retrievePaymentIntent($validated['external_payment_reference']);
        } catch (ApiErrorException $e) {
            return new BaseResponse(422, 422, 'Could not retrieve this payment from Stripe.');
        }

        $verifiedPayment = $this->paymentVerifier->verify($paymentIntent);

        // The core protection this section exists for: the claimed plan
        // name means nothing on its own - only the independently-verified
        // Stripe amount/currency decide what was actually paid for. A
        // cheaper real payment can never activate a pricier/longer plan
        // just because the payload says so.
        if ($verifiedPayment['amount'] !== $plan['amount'] || $verifiedPayment['currency'] !== strtolower($plan['currency'])) {
            return new BaseResponse(422, 422, "The verified payment amount/currency does not match the \"{$validated['plan']}\" plan's expected price.");
        }

        if ($verifiedPayment['customer_id'] && $verifiedPayment['customer_id'] !== $validated['external_customer_id']) {
            return new BaseResponse(422, 422, 'The payment does not belong to the given customer.');
        }

        if (! $verifiedPayment['customer_id'] && ! $verifiedPayment['payer_email']) {
            return new BaseResponse(422, 422, 'Could not independently verify an identity for this payment (no Stripe customer or receipt email on file).');
        }

        // Identity cross-check: prefer the Stripe Customer's own email (if a
        // Customer was attached to this payment); otherwise fall back to the
        // payment's own receipt_email/billing details - WooCommerce Stripe
        // Gateway does not guarantee a saved Customer for every order.
        // How strongly this buyer's identity is established decides whether
        // a SECOND Stripe customer may be attached to an existing account
        // further down - see WordPressUserProvisioningService::
        // linkAdditionalCustomerOrReject(). A Customer record Stripe holds
        // is proof; a receipt_email the payer typed at checkout is not.
        $validated['identity_verified_via'] = \App\Models\UserStripeCustomer::VERIFIED_VIA_MANUAL;

        if ($verifiedPayment['customer_id']) {
            try {
                $customer = $this->stripe->retrieveCustomer($verifiedPayment['customer_id']);
            } catch (ApiErrorException $e) {
                return new BaseResponse(422, 422, 'Could not retrieve this customer from Stripe.');
            }

            if ($customer->email && strcasecmp($customer->email, $validated['email']) !== 0) {
                return new BaseResponse(422, 422, 'The email does not match the Stripe customer on file.');
            }

            // Only when Stripe's own Customer actually carries an email we
            // matched. A Customer with no email on file proves nothing.
            if ($customer->email) {
                $validated['identity_verified_via'] = \App\Models\UserStripeCustomer::VERIFIED_VIA_STRIPE_CUSTOMER;
            }
        } elseif ($verifiedPayment['payer_email'] && strcasecmp($verifiedPayment['payer_email'], $validated['email']) !== 0) {
            return new BaseResponse(422, 422, 'The email does not match the payment on file.');
        }

        try {
            $user = $this->provisioning->provisionFromPayment($validated, $verifiedPayment, $plan['duration_days']);
        } catch (ProvisioningConflictException $e) {
            return new BaseResponse(409, 409, $e->getMessage());
        }

        $setup = $this->provisionPasswordSetup($user);

        return new BaseResponse(
            STATUS_CODE_OK,
            STATUS_CODE_OK,
            'Subscription synced',
            [
                'user_id' => $user->id,
                'email' => $user->email,
                'status' => $user->status,
                'created' => $setup['created'],
                'password_setup_sent' => $setup['password_setup_sent'],
            ]
        );
    }
}
