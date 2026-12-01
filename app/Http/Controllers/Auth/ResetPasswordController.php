<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Foundation\Auth\ResetsPasswords;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * The Blade password reset, for administrators.
 *
 * Customers no longer arrive here at all - their emails link to the Vue
 * application, which posts to the API instead (see
 * App\Notifications\CustomerPasswordReset). This controller stays as it was
 * for the admin panel's own reset flow.
 *
 * The one change is that it no longer signs everyone in afterwards.
 * ResetsPasswords::resetPassword() ends with $this->guard()->login($user),
 * which is how a coach who followed a setup link ended up authenticated on
 * /home looking at the administrative dashboard. Auto-login is now limited
 * to accounts that are allowed in there.
 */
class ResetPasswordController extends Controller
{
    use ResetsPasswords;

    /**
     * Where to redirect administrators after resetting their password.
     *
     * @var string
     */
    protected $redirectTo = '/home';

    /**
     * Reset the given user's password.
     *
     * Overrides the trait so the sign-in at the end is conditional.
     * Everything else - the hash, the remember token, and the PasswordReset
     * event the broker relies on to delete the used token - is unchanged,
     * so expiry and single-use behave exactly as before.
     *
     * @param  \Illuminate\Contracts\Auth\CanResetPassword|\App\Models\User  $user
     * @param  string  $password
     * @return void
     */
    protected function resetPassword($user, $password)
    {
        $user->password = Hash::make($password);
        $user->setRememberToken(Str::random(60));
        $user->save();

        event(new PasswordReset($user));

        // Only sign in someone who belongs in the panel this redirects to.
        // A coaching account still gets its password set - that part
        // succeeded and must stand - but no session, and it is sent to the
        // Vue login instead.
        if ($user->canAccessAdminPanel()) {
            $this->guard()->login($user);
        }
    }

    /**
     * Where to send the user once the password is set.
     *
     * @return string
     */
    public function redirectPath()
    {
        $email = (string) request()->input('email');

        if ('' !== $email) {
            $user = User::where('email', $email)->first();

            if ($user && ! $user->canAccessAdminPanel()) {
                return rtrim((string) config('app.frontend_url'), '/') . '/login?reset=1';
            }
        }

        return $this->redirectTo;
    }
}
