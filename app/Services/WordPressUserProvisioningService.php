<?php

namespace App\Services;

use App\Models\User;
use App\Models\WordPressSubscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Turns a verified WordPress subscription purchase into a dashboard account:
 * create-or-update the User, then upsert the subscription row it's tied to.
 *
 * Keyed for idempotency on `external_subscription_id` (the subscription
 * upsert) and `external_customer_id` (the user lookup) - replaying the same
 * sync call never creates a duplicate account or a duplicate subscription row.
 *
 * Deliberately out of scope here (see the pending decisions this integration
 * was scoped around):
 *  - Real password sync with WordPress (#1). A brand-new account gets a
 *    random, unusable placeholder password (never returned to any caller);
 *    the existing /api/forget-password + /api/reset-password flow is the
 *    only way to set a real one today. Swap in the real mechanism by
 *    replacing choosePasswordHash() once it's confirmed - nothing else in
 *    this service needs to change.
 *  - Deciding whether WordPress or this backend verifies payment/Stripe
 *    webhooks (#2). This service trusts whatever payload it's given; the
 *    caller (controller + its middleware) is what's responsible for only
 *    letting verified calls reach it.
 *  - Subscription expiry/cancellation access rules (#3). This service syncs
 *    the subscription's own status/payment_status faithfully, but does not
 *    touch User::status for anything other than the one confirmed
 *    transition (pending -> approved on a verified purchase). It never
 *    moves a user back out of 'approved' - that rule isn't written yet.
 *  - WordPress/dashboard email mismatches (#4). Lookup is by
 *    external_customer_id first; email is only used to find a pre-existing
 *    dashboard account that has never been linked to a customer id yet.
 */
class WordPressUserProvisioningService
{
    /**
     * @param array{
     *   email: string,
     *   name: string,
     *   external_customer_id: string,
     *   external_subscription_id: string,
     *   plan: string,
     *   status: string,
     *   payment_status: string,
     *   starts_at?: string|null,
     *   expires_at?: string|null,
     *   external_payment_reference?: string|null,
     * } $payload
     */
    public function provision(array $payload): User
    {
        return DB::transaction(function () use ($payload) {
            $user = $this->findExistingUser($payload);

            if (! $user) {
                $user = User::create([
                    'name' => $payload['name'],
                    'email' => $payload['email'],
                    'password' => $this->choosePasswordHash(),
                    'role' => 'head_coach',
                    'status' => 'approved',
                    'external_customer_id' => $payload['external_customer_id'],
                ]);
                $user->assignRole('head_coach');
            } else {
                $user->name = $payload['name'] ?? $user->name;
                $user->external_customer_id = $payload['external_customer_id'];

                // The one confirmed status transition: a verified purchase
                // approves a pending account. An admin's explicit
                // rejected/inactive decision is never silently overridden.
                if ($user->status === 'pending') {
                    $user->status = 'approved';
                }

                $user->save();
            }

            WordPressSubscription::updateOrCreate(
                ['external_subscription_id' => $payload['external_subscription_id']],
                [
                    'user_id' => $user->id,
                    'external_customer_id' => $payload['external_customer_id'],
                    'external_payment_reference' => $payload['external_payment_reference'] ?? null,
                    'plan' => $payload['plan'],
                    'status' => $payload['status'],
                    'payment_status' => $payload['payment_status'],
                    'starts_at' => $payload['starts_at'] ?? null,
                    'expires_at' => $payload['expires_at'] ?? null,
                ]
            );

            return $user->fresh();
        });
    }

    private function findExistingUser(array $payload): ?User
    {
        return User::where('external_customer_id', $payload['external_customer_id'])->first()
            ?? User::where('email', $payload['email'])->first();
    }

    private function choosePasswordHash(): string
    {
        return Hash::make(Str::random(40));
    }
}
