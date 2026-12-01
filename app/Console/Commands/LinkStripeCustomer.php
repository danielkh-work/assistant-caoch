<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\UserStripeCustomer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Link a second Stripe customer id to an existing dashboard account, after
 * a human has checked that it really is the same person.
 *
 * This is the resolution for the 409 a returning buyer hits when they reach
 * Stripe as a different Customer - typically a guest checkout the first
 * time and a signed-in one the next.
 *
 * It is deliberately a reviewed action rather than something the sync does
 * by itself. The only evidence tying the two identities together is an
 * email address, and nothing in this flow verifies one: Stripe does not
 * verify customer emails, WooCommerce just copies the billing field. Auto-
 * linking on that would let anyone attach their payment to anyone else's
 * account by typing their address at checkout.
 *
 * Once linked, every later payment on that customer finds the right
 * account on its own, so this is a one-off per customer, not per renewal.
 */
class LinkStripeCustomer extends Command
{
    protected $signature = 'subscriptions:link-stripe-customer
                            {user : Dashboard user id or email}
                            {customer : Stripe customer id (cus_... or the plugin\'s wcguest_... form)}
                            {--force : Skip the confirmation prompt}';

    protected $description = 'Link an additional Stripe customer id to an existing account (Super Admin, after review)';

    public function handle(): int
    {
        $needle = (string) $this->argument('user');
        $customerId = trim((string) $this->argument('customer'));

        $user = is_numeric($needle)
            ? User::find((int) $needle)
            : User::where('email', $needle)->first();

        if (! $user) {
            $this->error("No dashboard account matches \"{$needle}\".");

            return self::FAILURE;
        }

        if ($user->external_customer_id === $customerId) {
            $this->info('That is already this account\'s primary Stripe customer. Nothing to do.');

            return self::SUCCESS;
        }

        $existing = UserStripeCustomer::where('external_customer_id', $customerId)->first();

        if ($existing) {
            if ($existing->user_id === $user->id) {
                $this->info('Already linked to this account. Nothing to do.');

                return self::SUCCESS;
            }

            // Moving a customer between accounts is not a thing this command
            // does quietly - that really would be an account takeover tool.
            $this->error("That Stripe customer is already linked to user #{$existing->user_id}. Unlink it there first.");

            return self::FAILURE;
        }

        $clash = User::where('external_customer_id', $customerId)->first();

        if ($clash) {
            $this->error("That Stripe customer is the primary id of user #{$clash->id}. Refusing.");

            return self::FAILURE;
        }

        $this->line('');
        $this->line("  Account      : #{$user->id}  {$user->email}  ({$user->role}, {$user->status})");
        $this->line("  Primary id   : " . ($user->external_customer_id ?: '(none)'));
        $this->line("  Linking      : {$customerId}");
        $this->line('');
        $this->warn('Only do this once you have confirmed, outside the dashboard, that both');
        $this->warn('purchases were made by the same person.');

        if (! $this->option('force') && ! $this->confirm('Link them?', false)) {
            $this->info('Aborted.');

            return self::SUCCESS;
        }

        UserStripeCustomer::create([
            'user_id' => $user->id,
            'external_customer_id' => $customerId,
            'verified_via' => UserStripeCustomer::VERIFIED_VIA_MANUAL,
        ]);

        Log::info('Stripe customer linked to an account by an administrator.', [
            'user_id' => $user->id,
            'external_customer_id' => $customerId,
        ]);

        $this->info("Linked. Future payments on {$customerId} will renew account #{$user->id} automatically.");

        return self::SUCCESS;
    }
}
