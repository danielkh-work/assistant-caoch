<?php

namespace App\Support;

/**
 * Builds the link a customer follows to set or reset their password.
 *
 * One place, because the two notifications that send such a link (first-time
 * setup after a purchase, and an ordinary forgotten password) must agree
 * exactly with the route the Vue application serves. A mismatch here is a
 * dead link in a real customer's inbox, which nobody notices until someone
 * complains.
 *
 * Deliberately built from config('app.frontend_url'), never from APP_URL:
 * APP_URL points at this API and the Blade admin panel behind it, which is
 * exactly where a customer must not be sent.
 */
class PasswordResetUrl
{
    /**
     * @param string $token Plaintext reset token from the password broker.
     * @param string $email Account email.
     */
    public static function for(string $token, string $email): string
    {
        $base = rtrim((string) config('app.frontend_url'), '/');

        // Query string, not a path segment: the Vue router reads
        // route.query.token / route.query.email on /reset-password.
        return $base . '/reset-password?' . http_build_query([
            'token' => $token,
            'email' => $email,
        ]);
    }
}
