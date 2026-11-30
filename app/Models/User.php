<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Permission;
class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, HasRoles, SoftDeletes {
        HasRoles::hasPermissionTo as roleHasPermissionTo;
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'head_coach_id',
        'league_id',
        'team_id',
        'sport_id',
        'is_subscribe',
        'role',
        'status',
        'subscription_id',
        'external_customer_id',
        'image','is_subscribed',
        'code',
        'encrypted_password',
        'session_id',
        'is_loggin',
    ];
 
      
    
    public function assistants()
    {
        return $this->hasMany(User::class, 'head_coach_id')->where('role', 'assistant_coach');
      
    }

    public function league()
    {
        return $this->belongsTo(League::class);
    }

    public function leagueTeam()
    {
        return $this->belongsTo(LeagueTeam::class, 'team_id');
    }

    public function wordpressSubscriptions()
    {
        return $this->hasMany(WordPressSubscription::class);
    }
    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'encrypted_password',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'is_loggin' => 'boolean',
        'subscription_access_override' => 'boolean',
        'subscription_override_updated_at' => 'datetime',
    ];

    /**
     * The only writer of subscription_access_override - deliberately not in
     * $fillable, so no mass-assignment path (API input, WordPress sync
     * payload, etc.) can flip it. Only SubscriptionAdminController, gated by
     * the subscription.override.manage permission, calls this.
     */
    public function setSubscriptionOverride(bool $enabled, int $changedByUserId): void
    {
        $this->subscription_access_override = $enabled;
        $this->subscription_override_updated_by = $changedByUserId;
        $this->subscription_override_updated_at = now();
        $this->save();
    }

       public static function generateUniqueCode()
    {
        do {
            $code = rand(1000, 9999); // 4-digit number
        } while (self::where('code', $code)->exists());

        return $code;
    }

    /**
     * Permissions explicitly revoked for this one user, overriding whatever
     * their role(s) would otherwise grant. Spatie has no native "deny" concept -
     * this table is how a per-user decrease from the role default is represented.
     */
    public function deniedPermissions()
    {
        return $this->belongsToMany(Permission::class, 'user_denied_permissions')->withTimestamps();
    }

    /**
     * Overrides Spatie's HasPermissions::hasPermissionTo() so an explicit deny
     * always wins, even if a role would otherwise grant the same permission.
     */
    public function hasPermissionTo($permission, $guardName = null): bool
    {
        $name = $permission instanceof Permission ? $permission->name : $permission;

        if (is_string($name) && $this->deniedPermissions()->where('name', $name)->exists()) {
            return false;
        }

        return $this->roleHasPermissionTo($permission, $guardName);
    }

    /**
     * Single source of truth for "what can this user actually do": role-granted
     * permissions plus direct grants, minus explicit per-user denials.
     */
    public function effectivePermissionNames()
    {
        $names = $this->getAllPermissions()->pluck('name')
            ->diff($this->deniedPermissions()->pluck('name'))
            ->values();

        // getAllPermissions() lazily loads Spatie's own `permissions` relation
        // (direct grants only, usually empty for role-based users) onto this
        // model. Callers commonly do $user['permissions'] = effectivePermissionNames();
        // then serialize $user - Eloquent's toArray() merges relations AFTER
        // attributes, so that now-cached empty relation silently overwrites
        // the attribute we just set. Clear it so serialization isn't shadowed.
        $this->unsetRelation('permissions');

        return $names;
    }

    /**
     * Account types created for coaching, never for running the platform.
     *
     * Everything the WordPress/Stripe flow provisions lands in this set, as
     * do the subordinate accounts a Head Coach creates. None of them has any
     * business inside the Blade admin panel.
     */
    public const COACHING_ROLES = [
        'head_coach',
        'assistant_coach',
        'performance_coach',
        'qb',
    ];

    /**
     * Escape hatch for the one legitimate case: seeding or repairing the
     * administrator account itself, from a console command or a seeder.
     */
    protected static bool $allowAdminEmailAssignment = false;

    /**
     * Run a callback with the admin-email guard lifted.
     *
     * @template TReturn
     * @param  callable():TReturn  $callback
     * @return TReturn
     */
    public static function withAdminEmailAssignment(callable $callback)
    {
        static::$allowAdminEmailAssignment = true;

        try {
            return $callback();
        } finally {
            static::$allowAdminEmailAssignment = false;
        }
    }

    /**
     * The addresses config/admin_panel.php grants the panel to.
     *
     * @return array<int, string>
     */
    public static function adminAllowList(): array
    {
        return array_values(array_filter(array_map(
            static fn ($email) => strtolower(trim($email)),
            explode(',', (string) config('admin_panel.emails'))
        )));
    }

    public static function emailIsAdminAllowListed(?string $email): bool
    {
        return in_array(strtolower(trim((string) $email)), self::adminAllowList(), true);
    }

    /**
     * Stop any account claiming an address that grants the admin panel.
     *
     * A model event rather than a check in each controller, because there
     * are ten separate places that write users.email - profile update,
     * subordinate creation in two controllers, WordPress provisioning, the
     * admin screens - and an allow list that one forgotten write path can
     * forge is not an allow list. AuthController::profileUpdate in
     * particular assigned $request->email with no validation at all, so any
     * coach could have taken an allow-listed address and let themselves in.
     *
     * Holders of super_admin are exempt: that role is granted deliberately,
     * by someone who already had the panel.
     */
    protected static function booted(): void
    {
        static::saving(function (self $user) {
            if (! $user->isDirty('email')) {
                return;
            }

            if (! self::emailIsAdminAllowListed($user->email)) {
                return;
            }

            if (static::$allowAdminEmailAssignment) {
                return;
            }

            if ($user->exists && $user->hasRole('super_admin')) {
                return;
            }

            Log::warning('Blocked an attempt to assign an admin allow-listed email.', [
                'user_id' => $user->id,
                'attempted_email' => $user->email,
            ]);

            throw new \App\Exceptions\AdminEmailAssignmentException(
                'That email address cannot be used on this account.'
            );
        });
    }

    /**
     * Is this a coaching account rather than a platform administrator?
     *
     * Note this is informational, not the gate - see canAccessAdminPanel()
     * for why the `role` column cannot answer the gate's question.
     */
    public function isCoachingAccount(): bool
    {
        if (in_array((string) $this->role, self::COACHING_ROLES, true)) {
            return true;
        }

        return $this->hasAnyRole(self::COACHING_ROLES);
    }

    /**
     * May this account use the Blade admin panel?
     *
     * An explicit allow list, because neither of the obvious signals works:
     *
     *  - `users.role` is an enum of coaching types with NOT NULL DEFAULT
     *    'head_coach'. There is no value meaning "administrator", so the
     *    real admin account reads as head_coach too. Gating on it would
     *    lock the actual administrator out.
     *  - Permissions are useless here: UserTypeRolesSeeder gives head_coach
     *    every permission in the system, so `permission:` or `can:` would
     *    pass a coach straight through.
     *
     * So: the platform-level super_admin role, or an address named in
     * config/admin_panel.php. Everything else is refused, which is the right
     * default for a panel that can read and edit every league on the
     * platform.
     */
    public function canAccessAdminPanel(): bool
    {
        if ($this->hasRole('super_admin')) {
            return true;
        }

        $allowed = array_filter(array_map(
            static fn ($email) => strtolower(trim($email)),
            explode(',', (string) config('admin_panel.emails'))
        ));

        return in_array(strtolower((string) $this->email), $allowed, true);
    }

    /**
     * Send the password reset link, to the right place for this account.
     *
     * A customer gets a link into the Vue application. An administrator
     * keeps the framework's own Blade reset page, so the existing admin
     * password reset continues to work exactly as before.
     */
    public function sendPasswordResetNotification($token): void
    {
        if ($this->canAccessAdminPanel()) {
            $this->notify(new \Illuminate\Auth\Notifications\ResetPassword($token));

            return;
        }

        $this->notify(new \App\Notifications\CustomerPasswordReset($token));
    }
}
