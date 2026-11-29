<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ProvisioningConflictException;
use App\Http\Controllers\Controller;
use App\Http\Responses\BaseResponse;
use App\Services\StripeService;
use App\Services\StripeSubscriptionResolver;
use App\Services\WordPressUserProvisioningService;
use Illuminate\Http\Request;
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
 */
class WordPressSubscriptionSyncController extends Controller
{
    public function __construct(
        private StripeService $stripe,
        private StripeSubscriptionResolver $resolver,
        private WordPressUserProvisioningService $provisioning,
    ) {
    }

    public function sync(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|email|max:255',
            'name' => 'required|string|max:255',
            'external_customer_id' => 'required|string|max:255',
            'external_subscription_id' => 'required|string|max:255',
            'external_payment_reference' => 'nullable|string|max:255',
            // Only ever used the moment the account is first created - see
            // WordPressUserProvisioningService::choosePasswordHash(). HTTPS
            // is assumed to be enforced in front of this endpoint (by the
            // web server / load balancer), not re-checked here.
            'initial_password' => 'nullable|string|min:8|max:255',
        ]);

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

        $snapshot = $this->resolver->resolve($subscription);

        try {
            $user = $this->provisioning->provision($validated, $snapshot);
        } catch (ProvisioningConflictException $e) {
            return new BaseResponse(409, 409, $e->getMessage());
        }

        return new BaseResponse(
            STATUS_CODE_OK,
            STATUS_CODE_OK,
            'Subscription synced',
            [
                'user_id' => $user->id,
                'email' => $user->email,
                'status' => $user->status,
            ]
        );
    }
}
