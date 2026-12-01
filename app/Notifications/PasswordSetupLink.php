<?php

namespace App\Notifications;

use App\Support\PasswordResetUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "Set your password" for an account this system created on someone's
 * behalf, after a verified WordPress/Stripe purchase.
 *
 * The token, the table it lives in, the expiry and the page the link lands
 * on are all the framework's existing password-reset machinery - nothing
 * bespoke. The only thing that differs from Laravel's stock ResetPassword
 * notification is the wording: a customer who has never had an account
 * cannot "reset" a password they never chose, and an email telling them to
 * do so reads like a phishing attempt.
 *
 * Deliberately NOT ShouldQueue. The registration API has to report back
 * whether the mail was actually handed to the mailer (`password_setup_sent`),
 * and a queued notification is only ever "accepted for later" - reporting
 * that as sent would be a lie the WordPress side then repeats to the
 * customer. Retries are handled by SendPasswordSetupLink, which is queued,
 * on the failure path only.
 */
class PasswordSetupLink extends Notification
{
    use Queueable;

    public function __construct(private string $token)
    {
    }

    /**
     * @return array<int, string>
     */
    public function via(mixed $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(mixed $notifiable): MailMessage
    {
        // Into the Vue application, never the Blade reset page behind
        // APP_URL. That page belongs to the admin panel: it signs the user
        // into the web session and lands them on /home, which for a coach
        // meant arriving inside the administrative dashboard.
        $url = PasswordResetUrl::for($this->token, $notifiable->getEmailForPasswordReset());

        $minutes = config('auth.passwords.' . config('auth.defaults.passwords') . '.expire');

        return (new MailMessage())
            ->subject('Set your password')
            ->greeting('Your account is ready')
            ->line('Your subscription is active and your coaching account has been created. Choose a password to sign in for the first time.')
            ->action('Set your password', $url)
            ->line("This link expires in {$minutes} minutes and can only be used once.")
            ->line('If it expires before you use it, choose "Forgot password" on the login page and we will send you a new one.')
            ->line('If you did not make this purchase, you can ignore this email - no password will be set.');
    }
}
