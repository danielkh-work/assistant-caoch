<?php

namespace App\Services;

use App\Exceptions\ProvisioningConflictException;
use App\Models\User;
use App\Models\WordPressSubscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Turns a verified WordPress subscription purchase into a dashboard account:
 * create-or-update the User, then upsert the subscription row it's tied to.
 *
 * Both arguments are already verified by the caller before this runs:
 * $identity is the registration payload's identity fields, and $snapshot is
 * StripeSubscriptionResolver's output from a *freshly retrieved* Stripe
 * Subscription object - never the caller's own claimed status/payment_status
 * strings. That split is what stops a payload from approving itself just by
 * saying status=active.
 *
 * Idempotent on `external_subscription_id` (the subscription upsert) and
 * `external_customer_id` (the user lookup).
 *
 * Deliberately out of scope here (see the pending decisions this integration
 * was scoped around):
 *  - Ongoing password-change sync with WordPress (#6, follow-up). A
 *    brand-new account can receive a real password at registration time
 *    (identity['initial_password'], already hashed by the caller's HTTPS
 *    channel - see choosePasswordHash()); after that, this service never
 *    touches an existing user's password again, on any sync.
 *  - Subscription expiry/cancellation access rules. This service only ever
 *    grants approval (pending -> approved, or a brand-new account straight
 *    to approved) when the snapshot is eligible - status 'active' and
 *    payment_status 'paid'. It never moves a user back out of 'approved'
 *    for an ineligible snapshot - revoking access on expiry/cancellation is
 *    a separate, still-unconfirmed business rule (see
 *    SubscriptionEligibilityService, which is built but not wired to any
 *    route yet for exactly this reason).
 *  - WordPress/dashboard email mismatches on *first contact*. An email that
 *    already belongs to a dashboard account not linked to this Stripe
 *    customer is a ProvisioningConflictException, not an auto-link - see
 *    the class doc on that exception.
 */
class WordPressUserProvisioningService
{
    public function __construct(private StripeSubscriptionResolver $resolver)
    {
    }

    /**
     * @param array{
     *   email: string,
     *   name: string,
     *   external_customer_id: string,
     *   external_subscription_id: string,
     *   external_payment_reference?: string|null,
     *   initial_password?: string|null,
     * } $identity
     * @param array{status: string, payment_status: string, plan: string, starts_at: ?\Carbon\Carbon, expires_at: ?\Carbon\Carbon} $snapshot
     *
     * @throws ProvisioningConflictException
     */
    public function provision(array $identity, array $snapshot): User
    {
        return DB::transaction(function () use ($identity, $snapshot) {
            $eligible = $snapshot['status'] === 'active' && $snapshot['payment_status'] === 'paid';

            $user = User::where('external_customer_id', $identity['external_customer_id'])->first();

            if ($user) {
                $this->assertNoRoleConflict($user, $identity);
                $this->approveIfEligibleAndPending($user, $eligible);
            } else {
                $user = $this->createOrRejectConflict($identity, $eligible);
            }

            $this->syncSubscriptionRecord($user, $identity, $snapshot, null);

            return $user->fresh();
        });
    }

    /**
     * Webhook entry point: the subscription/payment side of the same sync,
     * usable before a User even exists yet (user_id stays null until a
     * registration call links it - see syncSubscriptionRecord()). Guards
     * against a stale, out-of-order event overwriting a newer state via
     * $stripeEventCreatedAt.
     */
    public function syncSubscriptionFromWebhook(
        string $externalCustomerId,
        string $externalSubscriptionId,
        array $snapshot,
        \Carbon\Carbon $stripeEventCreatedAt,
        ?string $externalPaymentReference = null
    ): WordPressSubscription {
        return DB::transaction(function () use (
            $externalCustomerId,
            $externalSubscriptionId,
            $snapshot,
            $stripeEventCreatedAt,
            $externalPaymentReference
        ) {
            $existing = WordPressSubscription::where('external_subscription_id', $externalSubscriptionId)->first();

            if ($existing && $existing->stripe_event_created_at
                && $existing->stripe_event_created_at->greaterThan($stripeEventCreatedAt)) {
                // A newer event already landed - this one arrived late
                // (Stripe does not guarantee delivery order). Leave the row
                // alone rather than overwrite a newer state with an older one.
                return $existing;
            }

            $eligible = $snapshot['status'] === 'active' && $snapshot['payment_status'] === 'paid';
            $user = $existing?->user_id ? User::find($existing->user_id) : null;

            if ($user && $user->status === 'pending' && $eligible) {
                $user->status = 'approved';
                $user->save();
            }

            $record = WordPressSubscription::updateOrCreate(
                ['external_subscription_id' => $externalSubscriptionId],
                [
                    'user_id' => $existing?->user_id,
                    'external_customer_id' => $externalCustomerId,
                    'external_payment_reference' => $externalPaymentReference,
                    'plan' => $snapshot['plan'],
                    'status' => $snapshot['status'],
                    'payment_status' => $snapshot['payment_status'],
                    'starts_at' => $snapshot['starts_at'],
                    'expires_at' => $snapshot['expires_at'],
                    'stripe_event_created_at' => $stripeEventCreatedAt,
                    'last_paid_through_at' => $this->resolveLastPaidThroughAt($existing, $snapshot),
                ]
            );

            return $record;
        });
    }

    /**
     * The grace-period anchor (SubscriptionEligibilityService): the most
     * recent period-end this subscription was actually paid through.
     * Advances only on a snapshot whose payment_status is 'paid'; otherwise
     * carries the previous value forward untouched - a failed renewal or a
     * cancellation must never reset or silently extend it.
     */
    private function resolveLastPaidThroughAt(?WordPressSubscription $existing, array $snapshot): ?\Carbon\Carbon
    {
        if ($snapshot['payment_status'] === 'paid') {
            return $snapshot['expires_at'] ?? $existing?->last_paid_through_at;
        }

        return $existing?->last_paid_through_at;
    }

    /**
     * Reached only when no user is linked to this Stripe customer id yet.
     * An email match here is either:
     *  - a legacy/pending account that has simply never been linked to
     *    Stripe before (external_customer_id is still null) - this is the
     *    normal "existing account subscribes for the first time" case the
     *    business requires, so it gets linked; or
     *  - an email already linked to a *different* Stripe customer id -
     *    genuinely two identities claiming one email, which is exactly the
     *    account-takeover shape this was built to refuse. That's a
     *    conflict, not a link.
     */
    private function createOrRejectConflict(array $identity, bool $eligible): User
    {
        $emailMatch = User::where('email', $identity['email'])->first();

        if ($emailMatch) {
            if ($emailMatch->external_customer_id !== null
                && $emailMatch->external_customer_id !== $identity['external_customer_id']) {
                Log::warning('WordPress provisioning: email is already linked to a different Stripe customer id.', [
                    'email' => $identity['email'],
                    'existing_user_id' => $emailMatch->id,
                    'existing_external_customer_id' => $emailMatch->external_customer_id,
                    'incoming_external_customer_id' => $identity['external_customer_id'],
                ]);

                throw new ProvisioningConflictException(
                    'This email is already linked to a different subscription. Manual review required.'
                );
            }

            $this->assertNoRoleConflict($emailMatch, $identity);
            $emailMatch->external_customer_id = $identity['external_customer_id'];
            $this->approveIfEligibleAndPending($emailMatch, $eligible);
            $emailMatch->save();

            return $emailMatch;
        }

        $user = User::create([
            'name' => $identity['name'],
            'email' => $identity['email'],
            'password' => $this->choosePasswordHash($identity['initial_password'] ?? null),
            'role' => 'head_coach',
            'status' => $eligible ? 'approved' : 'pending',
            'external_customer_id' => $identity['external_customer_id'],
        ]);
        $user->assignRole('head_coach');

        return $user;
    }

    private function assertNoRoleConflict(User $user, array $identity): void
    {
        if ($user->role !== 'head_coach') {
            Log::warning('WordPress provisioning: Stripe customer is linked to a non-head_coach account.', [
                'user_id' => $user->id,
                'role' => $user->role,
                'external_customer_id' => $identity['external_customer_id'],
            ]);

            throw new ProvisioningConflictException(
                'This subscription is linked to an account that is not a Head Coach. Manual review required.'
            );
        }
    }

    private function approveIfEligibleAndPending(User $user, bool $eligible): void
    {
        // The one confirmed status transition: a verified, eligible
        // purchase approves a pending account. An ineligible snapshot never
        // approves anyone, and an admin's explicit rejected/inactive
        // decision - or an already-approved account - is never touched.
        if ($user->status === 'pending' && $eligible) {
            $user->status = 'approved';
            $user->save();
        }
    }

    private function syncSubscriptionRecord(User $user, array $identity, array $snapshot, ?\Carbon\Carbon $stripeEventCreatedAt): void
    {
        $existing = WordPressSubscription::where('external_subscription_id', $identity['external_subscription_id'])->first();

        WordPressSubscription::updateOrCreate(
            ['external_subscription_id' => $identity['external_subscription_id']],
            [
                'user_id' => $user->id,
                'external_customer_id' => $identity['external_customer_id'],
                'external_payment_reference' => $identity['external_payment_reference'] ?? null,
                'plan' => $snapshot['plan'],
                'status' => $snapshot['status'],
                'payment_status' => $snapshot['payment_status'],
                'starts_at' => $snapshot['starts_at'],
                'expires_at' => $snapshot['expires_at'],
                'stripe_event_created_at' => $stripeEventCreatedAt,
                'last_paid_through_at' => $this->resolveLastPaidThroughAt($existing, $snapshot),
            ]
        );
    }

    /**
     * A plaintext password submitted over HTTPS at initial-registration time
     * only (never on a renewal/existing-user path - callers never pass
     * initial_password once a user already exists). An unconfirmed
     * ("placeholder") password is generated when none is supplied; see the
     * class doc's #1 note for why nothing stronger is assumed.
     */
    private function choosePasswordHash(?string $initialPassword): string
    {
        return Hash::make($initialPassword ?: Str::random(40));
    }
}
