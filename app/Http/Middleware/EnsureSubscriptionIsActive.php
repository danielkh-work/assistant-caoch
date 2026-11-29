<?php

namespace App\Http\Middleware;

use App\Models\SystemSetting;
use App\Models\User;
use App\Services\SubscriptionEligibilityService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Alias 'ensure.subscribed'. Checks the local, webhook-synced
 * SubscriptionEligibilityService on every request - no live Stripe call per
 * request. Applied to the protected dashboard API group in routes/api.php
 * (Phase 4) - deliberately NOT applied to: auth routes (login/logout/
 * password recovery), the Stripe webhook, the WordPress integration
 * endpoint, or the subscription-override/settings admin routes (a Super
 * Admin must be able to manage overrides even if their own account has no
 * subscription).
 *
 * Gated behind the 'subscription_enforcement_enabled' system setting
 * (default OFF - see SubscriptionAdminController::updateSettings()). This IS
 * the Phase 4 spec's requested "safe rollout procedure": removing the old
 * unconditional legacy-account bypass means every existing Head Coach
 * without a verified subscription would otherwise lose access the instant
 * this is wired in. Turning enforcement on is a deliberate Super Admin
 * action, taken only after the rollout report's existing accounts have been
 * reviewed and given overrides where needed - never a side effect of
 * deploying this code.
 *
 * A token that was valid when issued loses access the moment this check
 * fails on a later request (once enforcement is on) - there's no separate
 * "revoke existing tokens" step, the same pattern EnsureUserIsActive already
 * uses for status.
 */
class EnsureSubscriptionIsActive
{
    public function __construct(private SubscriptionEligibilityService $eligibility)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! SystemSetting::getBool('subscription_enforcement_enabled', false)) {
            return $next($request);
        }

        $user = $request->user();

        if ($user instanceof User && ! $this->eligibility->isEligible($user)) {
            return response()->json([
                'status' => STATUS_CODE_NOTAUTHORISED,
                'code' => 'SUBSCRIPTION_INACTIVE',
                'message' => 'Your subscription is not active. Please renew your subscription to continue.',
                'force_logout' => false,
            ], STATUS_CODE_NOTAUTHORISED);
        }

        return $next($request);
    }
}
