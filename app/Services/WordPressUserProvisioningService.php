<?php

namespace App\Services;

use App\Exceptions\ProvisioningConflictException;
use App\Models\ProcessedStripePayment;
use App\Models\User;
use App\Models\UserStripeCustomer;
use App\Models\WordPressSubscription;
use Carbon\Carbon;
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
    /**
     * Whether the most recent provision call created a brand-new account
     * rather than finding an existing one.
     *
     * The caller needs this to decide whether to email a password setup
     * link, and the returned User cannot answer it: a first purchase and a
     * renewal both hand back an ordinary User, and Eloquent's
     * wasRecentlyCreated is no help on the replayed-payment path, which
     * returns a re-read model. Set inside the transaction, read by the
     * controller once it has committed.
     */
    private bool $createdUser = false;

    public function __construct(private StripeSubscriptionResolver $resolver)
    {
    }

    /**
     * True when the last provision()/provisionFromPayment() call created
     * the account. Only meaningful immediately after such a call.
     */
    public function createdUserOnLastCall(): bool
    {
        return $this->createdUser;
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
        // Reset per call: the container may hand the same instance to two
        // requests in a long-running worker, and a stale `true` would email
        // a setup link to an existing customer.
        $this->createdUser = false;

        return DB::transaction(function () use ($identity, $snapshot) {
            $eligible = $snapshot['status'] === 'active' && $snapshot['payment_status'] === 'paid';

            $user = $this->findByCustomerId($identity['external_customer_id']);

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
     * WooCommerce Stripe Gateway (no WooCommerce Subscriptions) path: a
     * one-time PaymentIntent, not a Stripe Subscription - see
     * StripePaymentVerifier's class doc for why this can't reuse the
     * Subscription-mode snapshot shape.
     *
     * Append-only by design: each verified payment inserts its OWN
     * wordpress_subscriptions row (keyed by its own external_payment_reference,
     * unique) rather than updating one ongoing row. "Renewal" falls out of
     * this for free - SubscriptionEligibilityService already takes the max
     * last_paid_through_at across every row a billing owner has, so a later
     * payment's row simply out-ranks an earlier one. Nothing about the
     * eligibility/grace-period/override layer needed to change.
     *
     * @param array{
     *   email: string,
     *   name: string,
     *   external_customer_id: string,
     *   external_payment_reference: string,
     *   plan: string,
     *   initial_password?: string|null,
     * } $identity
     * @param array{succeeded: bool, amount: int, currency: string, customer_id: ?string, payer_email: ?string} $verifiedPayment
     *
     * @throws ProvisioningConflictException
     */
    public function provisionFromPayment(array $identity, array $verifiedPayment, int $durationDays): User
    {
        // See provision() - same reasoning.
        $this->createdUser = false;

        return DB::transaction(function () use ($identity, $verifiedPayment, $durationDays) {
            $reference = $identity['external_payment_reference'];

            // Claimed exactly once, regardless of how many times this exact
            // payment reference is submitted (WordPress retry, duplicate
            // webhook, or both) - a second call for the same payment is a
            // no-op from here on, not a second grant of access.
            $claimed = ProcessedStripePayment::query()->toBase()->insertOrIgnore([
                'external_payment_reference' => $reference,
                'user_id' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // lockForUpdate(), not a plain first(): two renewals for the same
            // customer landing back-to-back (a duplicate WordPress retry
            // racing a webhook, or two genuinely concurrent requests) must
            // not both read the same "current expiry" before either writes -
            // that would silently drop one renewal's extension. This holds
            // the row lock for the rest of the transaction, so a second
            // concurrent call blocks here until the first commits its new
            // wordpress_subscriptions row, and then correctly sees it when
            // computing its own extension in extendFromCurrentAccess().
            $user = $this->findByCustomerId($identity['external_customer_id'], lock: true);

            if (! $claimed) {
                // Already processed. Still resolve/return the user (e.g. the
                // caller may be a retried HTTP request that never saw the
                // first response), but grant nothing a second time.
                return ($user ?? User::where('email', $identity['email'])->firstOrFail())->fresh();
            }

            $eligible = $verifiedPayment['succeeded'];

            if ($user) {
                $this->assertNoRoleConflict($user, $identity);
                $this->approveIfEligibleAndPending($user, $eligible);
            } else {
                $user = $this->createOrRejectConflict($identity, $eligible);
            }

            ProcessedStripePayment::where('external_payment_reference', $reference)->update(['user_id' => $user->id]);

            $expiresAt = $eligible ? $this->extendFromCurrentAccess($user, $durationDays) : null;

            WordPressSubscription::create([
                'user_id' => $user->id,
                'external_customer_id' => $identity['external_customer_id'],
                'external_payment_reference' => $reference,
                'plan' => ucfirst($identity['plan']),
                'plan_key' => $identity['plan'],
                'payment_type' => 'payment_intent',
                'status' => $eligible ? 'active' : 'failed',
                'payment_status' => $eligible ? 'paid' : 'failed',
                'starts_at' => $eligible ? now() : null,
                'expires_at' => $expiresAt,
                'last_paid_through_at' => $expiresAt,
                'granted_days' => $durationDays,
                'payment_amount' => $verifiedPayment['amount'],
                'payment_currency' => $verifiedPayment['currency'],
            ]);

            return $user->fresh();
        });
    }

    /**
     * An early renewal (paying again before the current period actually
     * ends) must stack on top of the time already paid for, not discard it -
     * otherwise a renewal made a few days before expiry would net the user
     * *fewer* days than if they'd waited. Anchored on the max
     * last_paid_through_at across every row this user already has (covers
     * both a prior PaymentIntent-mode payment and a native Stripe
     * Subscription row, if this account was ever on one) - now() only when
     * that's already in the past (a lapsed renewal starts fresh from today).
     */
    private function extendFromCurrentAccess(User $user, int $durationDays): \Carbon\Carbon
    {
        $currentExpiry = WordPressSubscription::where('user_id', $user->id)->max('last_paid_through_at');
        $base = $currentExpiry ? \Carbon\Carbon::parse($currentExpiry) : now();

        return $base->isFuture() ? $base->copy()->addDays($durationDays) : now()->addDays($durationDays);
    }

    /**
     * Stripe's own payment_intent.succeeded/payment_intent.payment_failed
     * webhooks are deliberately NOT a provisioning path, unlike the
     * Subscription-mode webhook: a bare PaymentIntent carries no plan key,
     * so there is no way to know how many days to grant from the Stripe side
     * alone. This only records the independently-confirmed payment amount
     * for reconciliation/audit visibility - the WordPress registration API
     * call (which does carry the plan key) remains the only path that
     * actually grants access for a PaymentIntent-mode purchase.
     */
    public function recordPaymentForReconciliation(string $externalPaymentReference, array $verifiedPayment): void
    {
        if (WordPressSubscription::where('external_payment_reference', $externalPaymentReference)->exists()) {
            return; // the registration API call already recorded this one
        }

        Log::info('Stripe webhook: payment_intent confirmed ahead of any WordPress registration call.', [
            'external_payment_reference' => $externalPaymentReference,
            'amount' => $verifiedPayment['amount'],
            'currency' => $verifiedPayment['currency'],
            'customer_id' => $verifiedPayment['customer_id'],
        ]);
    }

    /**
     * A refund always arrives after the payment it refunds was already
     * provisioned (a charge can't be refunded before it succeeded), so -
     * unlike a fresh payment - this can safely act alone: it only revokes
     * the access that this one specific payment granted, never touching any
     * other payment's row, the user's password, role, or approval status.
     *
     * Full vs. partial is a real distinction, not a detail: a full refund is
     * an unambiguous "this purchase is being undone" signal, safe to act on
     * automatically. A partial refund (e.g. a goodwill credit, a pricing
     * adjustment) does NOT by itself mean access should be revoked - whether
     * it should is a business policy no one has confirmed, so this records
     * it for manual review instead of guessing an automatic proportional
     * reduction.
     */
    public function applyRefund(string $externalPaymentReference, bool $isFullyRefunded): void
    {
        $row = WordPressSubscription::where('external_payment_reference', $externalPaymentReference)->first();

        if (! $row) {
            Log::warning('Stripe webhook: refund for a payment reference with no matching local row.', [
                'external_payment_reference' => $externalPaymentReference,
            ]);

            return;
        }

        if (! $isFullyRefunded) {
            Log::warning('Stripe webhook: partial refund - access left unchanged, flagged for manual review.', [
                'external_payment_reference' => $externalPaymentReference,
                'user_id' => $row->user_id,
            ]);

            return;
        }

        $row->status = 'refunded';
        $row->payment_status = 'refunded';
        $row->expires_at = now();
        $row->last_paid_through_at = null;
        $row->save();

        // Clearing this row alone was not enough, and that was a real hole.
        // Each row's expires_at is cumulative - an early renewal's date is
        // built on top of the previous payment's - so a later row kept
        // carrying the refunded payment's days and the customer kept access
        // they had been given their money back for. Replaying the
        // entitlement from the payments that are still valid removes
        // exactly the refunded days and nothing else.
        $user = User::find($row->user_id);

        if ($user) {
            app(SubscriptionEntitlementCalculator::class)->recalculateFor($user);
        }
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
        // lockForUpdate() for the same reason as the external_customer_id
        // lookup above - this method only ever runs inside provision()'s or
        // provisionFromPayment()'s own transaction.
        $emailMatch = User::where('email', $identity['email'])->lockForUpdate()->first();

        if ($emailMatch) {
            $this->assertNoRoleConflict($emailMatch, $identity);

            if ($emailMatch->external_customer_id === null) {
                // First payment against an account that had none. Unchanged
                // behaviour: adopt it as the primary id.
                $emailMatch->external_customer_id = $identity['external_customer_id'];
            } elseif ($emailMatch->external_customer_id !== $identity['external_customer_id']) {
                // A returning buyer arriving as a different Stripe customer
                // - the commonest cause being a guest checkout the first
                // time and a signed-in one the next. Refusing this was
                // wrong; it is the same person and the same email.
                //
                // But it is only linked when Stripe's OWN Customer record
                // carries this account's email. The caller has already
                // fetched that Customer and compared it. A payer-supplied
                // receipt_email is NOT enough: anyone can type any address
                // into a guest checkout, and linking on that would let a
                // stranger attach their payment to someone else's account.
                // That case still raises a conflict for a human to judge.
                $this->linkAdditionalCustomerOrReject($emailMatch, $identity);
            }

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

        // The single place an account comes into existence, so the single
        // place this flag can honestly be set. Every other path through
        // this service found a user that already existed.
        $this->createdUser = true;

        return $user;
    }

    /**
     * The account a Stripe customer id belongs to - whether it is the
     * primary id on the user row or one linked to it later.
     */
    private function findByCustomerId(string $customerId, bool $lock = false): ?User
    {
        $query = User::where('external_customer_id', $customerId);

        if ($lock) {
            $query->lockForUpdate();
        }

        $user = $query->first();

        if ($user) {
            return $user;
        }

        $link = UserStripeCustomer::where('external_customer_id', $customerId)->first();

        if (! $link) {
            return null;
        }

        $linked = User::whereKey($link->user_id);

        if ($lock) {
            $linked->lockForUpdate();
        }

        return $linked->first();
    }

    /**
     * A second Stripe customer turning up on an existing account.
     *
     * This is NOT linked automatically, and the reason is worth stating
     * plainly because the opposite looks tempting: the only thing tying the
     * two identities together is an email address, and no email in this
     * flow is verified. Stripe does not verify customer emails - WooCommerce
     * sets them from whatever the buyer typed into the billing field - so
     * "Stripe's Customer record says coach@example.com" means only that
     * somebody typed that address, exactly like receipt_email does. Linking
     * on it would let anyone attach their payment to anyone else's account
     * by typing their address at checkout.
     *
     * So it stays a conflict, and a Super Admin links it after review with
     * `php artisan subscriptions:link-stripe-customer`. Once linked, every
     * later payment on that customer resolves to the right account on its
     * own (see findByCustomerId) - so the review happens once per customer,
     * not once per renewal, and no duplicate account is ever created.
     *
     * @throws ProvisioningConflictException always.
     */
    private function linkAdditionalCustomerOrReject(User $user, array $identity): void
    {
        Log::warning('WordPress provisioning: a second Stripe customer appeared for an existing account; needs review.', [
            'email' => $identity['email'],
            'existing_user_id' => $user->id,
            'existing_external_customer_id' => $user->external_customer_id,
            'incoming_external_customer_id' => $identity['external_customer_id'],
            'incoming_payment_reference' => $identity['external_payment_reference'] ?? null,
            'identity_verified_via' => $identity['identity_verified_via'] ?? null,
        ]);

        throw new ProvisioningConflictException(
            'This email is already linked to a different Stripe customer. If this is the same person buying again, a Super Admin can link the two after review. Manual review required.'
        );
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
