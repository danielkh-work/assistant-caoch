<?php

namespace App\Notifications;

use App\Support\PasswordResetUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "Forgot password" for a coaching account.
 *
 * Identical in substance to Laravel's stock ResetPassword notification -
 * same broker, same token, same expiry, same single use - but the link
 * points at the Vue application instead of this API's Blade reset page.
 *
 * That difference is the whole reason this class exists. The Blade page
 * belongs to the admin panel: it logs the user into the web session and
 * drops them on /home, which for a coach meant landing inside the
 * administrative dashboard. Customers now never touch it.
 *
 * Administrators keep the Blade flow - see User::sendPasswordResetNotification().
 */
class CustomerPasswordReset extends Notification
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
        $url = PasswordResetUrl::for($this->token, $notifiable->getEmailForPasswordReset());

        $minutes = config('auth.passwords.' . config('auth.defaults.passwords') . '.expire');

        return (new MailMessage())
            ->subject('Reset your password')
            ->greeting('Password reset')
            ->line('We received a request to reset the password on your account.')
            ->action('Choose a new password', $url)
            ->line("This link expires in {$minutes} minutes and can only be used once.")
            ->line('If you did not request this, you can ignore this email - your password will not change.');
    }
}
