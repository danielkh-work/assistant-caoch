<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps coaching accounts out of the Blade admin panel.
 *
 * The panel's own login form only ever accepted one hardcoded address, so
 * for a long time nothing else could get a web session and the routes were
 * left on `auth` alone. Password reset broke that assumption: Laravel's
 * ResetsPasswords trait logs a user in directly, bypassing the login form
 * entirely, so a coach who followed a setup link landed on /home with the
 * full administrative dashboard in front of them.
 *
 * Closing the reset path fixes the specific route in. This middleware is
 * the part that stops it mattering: whatever gets someone a web session,
 * a coaching account cannot read the panel.
 *
 * Note it cannot be a permission check. head_coach is seeded with every
 * permission in the system, so `permission:` middleware would pass it
 * straight through. See User::canAccessAdminPanel().
 */
class EnsureAdminPanelAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ! $user->canAccessAdminPanel()) {
            // Worth seeing in the log: a coaching account reaching here at
            // all means something handed it a web session, and that is the
            // thing to go and find.
            Log::warning('Coaching account blocked from the admin panel.', [
                'user_id' => $user->id,
                'role' => $user->role,
                'path' => $request->path(),
            ]);

            // 403 rather than a redirect, for two reasons: it is what an
            // authorization failure actually is, and it matches what the
            // rest of this panel already does for a non-super_admin (the
            // role:super_admin middleware on the subscription screens).
            // One panel answering the same question two different ways
            // would be its own small trap.
            abort(403, 'This account cannot access the administration area.');
        }

        return $next($request);
    }
}
