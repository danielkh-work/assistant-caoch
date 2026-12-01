<?php

namespace App\Http\Controllers;

use App\Models\SystemSetting;
use App\Models\User;
use App\Models\WordPressSubscription;
use App\Services\SubscriptionEligibilityService;
use Illuminate\Http\Request;

/**
 * The Blade/AdminLTE admin panel's Super Admin subscription screens
 * (routes/web.php, 'role:super_admin' - stricter than the panel's other
 * screens, which only require role_permission.manage). Same business logic
 * as the API's SubscriptionAdminController (SubscriptionEligibilityService,
 * SystemSetting, User::setSubscriptionOverride()) - this controller only
 * renders Blade instead of JSON, it doesn't duplicate any of that logic.
 */
class SubscriptionAdminWebController extends Controller
{
    public function index()
    {
        $eligibility = app(SubscriptionEligibilityService::class);

        $headCoaches = User::where('role', 'head_coach')
            ->get()
            ->map(function (User $headCoach) use ($eligibility) {
                $latestSubscription = WordPressSubscription::where('user_id', $headCoach->id)
                    ->orderByDesc('id')
                    ->first();

                return (object) [
                    'user' => $headCoach,
                    'subscription' => $latestSubscription,
                    'is_eligible' => $eligibility->isEligible($headCoach),
                    'subordinate_count' => User::where('head_coach_id', $headCoach->id)->count(),
                ];
            });

        return view('admin.subscriptions.index', compact('headCoaches'));
    }

    public function show(int $id)
    {
        $headCoach = User::where('role', 'head_coach')->findOrFail($id);
        $eligibility = app(SubscriptionEligibilityService::class);

        $subscriptions = WordPressSubscription::where('user_id', $headCoach->id)
            ->orderByDesc('id')
            ->get();

        $subordinates = User::where('head_coach_id', $headCoach->id)->get();

        // Chargebacks against this coach's payments, newest first, so
        // support can see at a glance why access stopped.
        $disputes = \App\Models\PaymentDispute::where('user_id', $headCoach->id)
            ->orderByDesc('id')
            ->get();

        $isEligible = $eligibility->isEligible($headCoach);
        $reason = $this->eligibilityReason($headCoach, $subscriptions, $isEligible);

        return view('admin.subscriptions.show', compact('headCoach', 'subscriptions', 'subordinates', 'disputes', 'isEligible', 'reason'));
    }

    public function toggleOverride(Request $request, int $id)
    {
        $request->validate([
            'enabled' => 'required|boolean',
            'confirmed' => 'required|accepted',
        ]);

        $headCoach = User::where('role', 'head_coach')->findOrFail($id);
        $headCoach->setSubscriptionOverride((bool) $request->boolean('enabled'), $request->user()->id);

        return redirect()->route('admin.subscriptions.show', $headCoach->id)
            ->with('success', $request->boolean('enabled')
                ? "Manual subscription access enabled for {$headCoach->name}."
                : "Manual subscription access disabled for {$headCoach->name}.");
    }

    public function settingsForm()
    {
        $gracePeriodDays = SystemSetting::getInt('subscription_grace_period_days', 0);
        $enforcementEnabled = SystemSetting::getBool('subscription_enforcement_enabled', false);

        $headCoachCount = User::where('role', 'head_coach')->count();
        $wouldBeBlockedCount = User::where('role', 'head_coach')
            ->get()
            ->reject(fn (User $hc) => app(SubscriptionEligibilityService::class)->isEligible($hc))
            ->count();

        return view('admin.subscriptions.settings', compact(
            'gracePeriodDays', 'enforcementEnabled', 'headCoachCount', 'wouldBeBlockedCount'
        ));
    }

    public function updateSettings(Request $request)
    {
        $data = $request->validate([
            'subscription_grace_period_days' => 'required|integer|min:0',
            'subscription_enforcement_enabled' => 'sometimes|boolean',
        ]);

        $enforcementEnabled = $request->boolean('subscription_enforcement_enabled');

        if ($enforcementEnabled) {
            $request->validate(['enforcement_confirmed' => 'required|accepted'], [
                'enforcement_confirmed.required' => 'You must confirm you understand the impact before enabling enforcement.',
                'enforcement_confirmed.accepted' => 'You must confirm you understand the impact before enabling enforcement.',
            ]);
        }

        SystemSetting::setInt('subscription_grace_period_days', $data['subscription_grace_period_days'], $request->user()->id);
        SystemSetting::setBool('subscription_enforcement_enabled', $enforcementEnabled, $request->user()->id);

        return redirect()->route('admin.subscriptions.settings.edit')
            ->with('success', 'Subscription settings updated.');
    }

    private function eligibilityReason(User $headCoach, $subscriptions, bool $isEligible): string
    {
        if ($headCoach->status !== 'approved') {
            return "Blocked: this Head Coach's own account status is '{$headCoach->status}', not approved.";
        }

        if ($headCoach->subscription_access_override) {
            return 'Allowed: manual Super Admin override is enabled.';
        }

        if ($subscriptions->contains(fn (WordPressSubscription $s) => $s->isActive())) {
            return 'Allowed: an active, paid Stripe subscription is on file.';
        }

        if (! $isEligible) {
            $everPaid = $subscriptions->contains(fn (WordPressSubscription $s) => $s->last_paid_through_at !== null);

            return $everPaid
                ? 'Blocked: the last paid period has ended and the configured grace period has also passed.'
                : 'Blocked: no successful payment has ever been recorded for this account.';
        }

        return 'Allowed: within the configured grace period after the last paid period.';
    }
}
