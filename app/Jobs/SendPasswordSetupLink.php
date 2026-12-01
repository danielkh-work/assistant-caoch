<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\PasswordSetupLinkSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * The retry path for a password setup email the registration request could
 * not deliver.
 *
 * Only ever dispatched after a synchronous attempt has already failed, so
 * the common case costs no queue work at all. It carries a user id rather
 * than a User model: by the time this runs the row may have changed, and
 * the sender re-reads it anyway.
 *
 * Safe to run more than once - PasswordSetupLinkSender is idempotent on
 * `users.password_setup_notified_at`, so a duplicate delivery of this job
 * sends nothing.
 */
class SendPasswordSetupLink implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * Five attempts over roughly three hours. Mail outages are usually
     * minutes, not days, and an invitation that arrives a day late is worse
     * than one that never arrives - the customer has already used "Forgot
     * password" by then.
     */
    public int $tries = 5;

    /**
     * @var array<int, int>
     */
    public array $backoff = [60, 300, 900, 3600];

    public function __construct(public int $userId)
    {
    }

    public function handle(PasswordSetupLinkSender $sender): void
    {
        $user = User::find($this->userId);

        if (! $user) {
            return;
        }

        $outcome = $sender->send($user);

        // Throwing is what tells the queue to apply $backoff and try again.
        // SKIPPED is not a failure - it means someone else already sent it.
        if ($outcome === PasswordSetupLinkSender::FAILED) {
            throw new \RuntimeException("Password setup link still undeliverable for user {$this->userId}.");
        }
    }

    public function failed(\Throwable $e): void
    {
        Log::error('Password setup link permanently failed; the customer must use "Forgot password".', [
            'user_id' => $this->userId,
            'exception' => $e->getMessage(),
        ]);
    }
}
