<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\SubscriptionEligibilityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Super Admin management of subscription overrides and the global grace
 * period. Gated by the subscription.override.manage / subscription.settings.manage
 * permissions (see SuperAdminRoleSeeder) - a platform-level role, distinct
 * from the per-team user_type roles (head_coach/assistant_coach/qb/
 * performance_coach) and the feature_tier plan roles.
 *
 * subscription_access_override is never written via mass assignment -
 * updateOverride() is the only path that can set it, via
 * User::setSubscriptionOverride().
 */
class SubscriptionAdminController extends Controller
{
    public function listHeadCoaches(Request $request): JsonResponse
    {
        $eligibility = app(SubscriptionEligibilityService::class);

        $headCoaches = User::where('role', 'head_coach')
            ->get(['id', 'name', 'email', 'status', 'subscription_access_override', 'subscription_override_updated_by', 'subscription_override_updated_at'])
            ->map(function (User $headCoach) use ($eligibility) {
                return [
                    'id' => $headCoach->id,
                    'name' => $headCoach->name,
                    'email' => $headCoach->email,
                    'status' => $headCoach->status,
                    'subscription_access_override' => (bool) $headCoach->subscription_access_override,
                    'override_updated_by' => $headCoach->subscription_override_updated_by,
                    'override_updated_at' => $headCoach->subscription_override_updated_at,
                    'is_eligible' => $eligibility->isEligible($headCoach),
                    'subordinate_count' => User::where('head_coach_id', $headCoach->id)->count(),
                ];
            });

        return response()->json(['status' => 200, 'data' => $headCoaches]);
    }

    public function updateOverride(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['enabled' => 'required|boolean']);

        $user = User::find($id);

        if (! $user) {
            return response()->json(['status' => 404, 'message' => 'User not found.'], 404);
        }

        if ($user->role !== 'head_coach') {
            return response()->json([
                'status' => 422,
                'message' => 'The subscription override can only be set on a Head Coach account.',
            ], 422);
        }

        $user->setSubscriptionOverride($data['enabled'], $request->user()->id);

        return response()->json([
            'status' => 200,
            'message' => $data['enabled'] ? 'Subscription override enabled.' : 'Subscription override disabled.',
            'data' => [
                'user_id' => $user->id,
                'subscription_access_override' => (bool) $user->subscription_access_override,
                'updated_by' => $request->user()->id,
                'updated_at' => $user->subscription_override_updated_at,
            ],
        ]);
    }

    public function getSettings(): JsonResponse
    {
        return response()->json([
            'status' => 200,
            'data' => [
                'subscription_grace_period_days' => SystemSetting::getInt('subscription_grace_period_days', 0),
                // Default OFF - see EnsureSubscriptionIsActive's class doc.
                // Flipping this on is the rollout's final, deliberate step,
                // taken only after reviewing the existing-accounts report.
                'subscription_enforcement_enabled' => SystemSetting::getBool('subscription_enforcement_enabled', false),
            ],
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'subscription_grace_period_days' => 'sometimes|required|integer|min:0',
            'subscription_enforcement_enabled' => 'sometimes|required|boolean',
        ]);

        if (array_key_exists('subscription_grace_period_days', $data)) {
            SystemSetting::setInt('subscription_grace_period_days', $data['subscription_grace_period_days'], $request->user()->id);
        }

        if (array_key_exists('subscription_enforcement_enabled', $data)) {
            SystemSetting::setBool('subscription_enforcement_enabled', $data['subscription_enforcement_enabled'], $request->user()->id);
        }

        return response()->json([
            'status' => 200,
            'message' => 'Subscription settings updated.',
            'data' => $data,
        ]);
    }
}
