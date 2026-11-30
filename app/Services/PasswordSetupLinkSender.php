<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\PasswordSetupLink;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;

/**
 * Emails a brand-new account its one-time password setup link, exactly once.
 *
 * Called *after* the provisioning transaction has committed, never inside
 * it. A mail failure must not undo a payment that Stripe has already taken
 * and an account that has already been created - so nothing here can throw
 * back into the caller, and the persistent "already notified" marker is
 * only written once a send has actually succeeded. A failed send leaves the
 * marker null on purpose, so the queued retry is still allowed to try.
 *
 * Two independent guards stop a duplicate email:
 *
 *  - `users.password_setup_notified_at` is the durable one. It survives the
 *    request, so a replayed payment event, a WordPress retry or a requeued
 *    job hours later all see that the mail already went.
 *  - A short cache lock covers the window the column cannot: two concurrent
 *    requests that both read a null marker before either has finished
 *    sending. The lock is deliberately short-lived, so a process that dies
 *    mid-send frees it and a retry can still get through.
 */
class PasswordSetupLinkSender
{
    public const SENT = 'sent';
    public const SKIPPED = 'skipped';
    public const FAILED = 'failed';

    /**
     * Attempt one send.
     *
     * @return string One of SENT, SKIPPED (already done / not applicable),
     *                or FAILED (worth retrying).
     */
    public function send(User $user): string
    {
        if ($user->password_setup_notified_at !== null) {
            return self::SKIPPED;
        }

        $lock = Cache::lock('password-setup-link:' . $user->id, 60);

        if (! $lock->get()) {
            // Another process is sending this very email right now. Saying
            // SKIPPED rather than FAILED is deliberate: queueing a retry
            // here would be a retry of someone else's in-flight work.
            return self::SKIPPED;
        }

        try {
            // Re-read inside the lock. The holder we just queued behind may
            // have completed the send between our first check and now.
            $fresh = User::find($user->id);

            if (! $fresh || $fresh->password_setup_notified_at !== null) {
                return self::SKIPPED;
            }

            // The framework's own broker and table - same token format,
            // same 60-minute expiry, same single-use deletion on redeem as
            // the "Forgot password" flow. createToken() rather than
            // sendResetLink() only so the customer gets "set your password"
            // wording, and so a retry isn't blocked by the broker's
            // 60-second per-user resend throttle.
            $token = Password::broker()->createToken($fresh);

            $fresh->notify(new PasswordSetupLink($token));

            // Written only now, after the mailer accepted the message.
            $fresh->forceFill(['password_setup_notified_at' => now()])->save();

            return self::SENT;
        } catch (\Throwable $e) {
            // Mail is down, misconfigured, or the transport rejected it.
            // The account and the payment stand; only the email failed.
            Log::error('Password setup link could not be sent.', [
                'user_id' => $user->id,
                'exception' => $e->getMessage(),
            ]);

            return self::FAILED;
        } finally {
            $lock->release();
        }
    }
}
