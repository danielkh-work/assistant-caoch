<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Responses\BaseResponse;
use App\Services\WordPressUserProvisioningService;
use Illuminate\Http\Request;

/**
 * Receives a verified WordPress subscription purchase and provisions (or
 * updates) the matching dashboard account. Sits behind
 * VerifyWordPressSyncSecret - see that class and
 * WordPressUserProvisioningService for what's intentionally not decided yet
 * (password sync, who verifies Stripe, expiry rules, email mismatches).
 */
class WordPressSubscriptionSyncController extends Controller
{
    public function __construct(private WordPressUserProvisioningService $provisioning)
    {
    }

    public function sync(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|email|max:255',
            'name' => 'required|string|max:255',
            'external_customer_id' => 'required|string|max:255',
            'external_subscription_id' => 'required|string|max:255',
            'external_payment_reference' => 'nullable|string|max:255',
            'plan' => 'required|string|max:255',
            'status' => 'required|string|in:active,canceled,expired,past_due',
            'payment_status' => 'required|string|in:paid,failed,pending',
            'starts_at' => 'nullable|date',
            'expires_at' => 'nullable|date',
        ]);

        $user = $this->provisioning->provision($validated);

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
