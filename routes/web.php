<?php

use App\Http\Controllers\LeagueController;
use App\Http\Controllers\PlayController;
use App\Http\Controllers\PlayerController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\PermissionController;
use App\Http\Controllers\UserPermissionController;
use App\Http\Controllers\SubscriptionAdminWebController;
use App\Http\Controllers\AdminFeatureSettingsController;
use Illuminate\Support\Facades\Route;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

Route::get('/', function () {
    return view('welcome');
});

// Self-registration disabled dashboard-wide; admin panel accounts are
// provisioned internally, dashboard users via the WordPress subscription flow.
Auth::routes(['register' => false]);
// 'auth' alone used to be the whole gate here, which was only ever safe
// because the panel's login form accepts one hardcoded address. Password
// reset logged users in without going near that form, so a coaching account
// could reach every route below. admin.panel is the gate that does not
// depend on how the session was obtained.
Route::middleware(['auth', 'admin.panel'])->group(function () {
    // Kept (not deleted) because AuthController::approveUser still names
    // this route; moved in here because it is an admin screen and was
    // reachable by anyone at all.
    Route::get('/pending-users', function () {
        return view('pending_user');
    })->name('pending-users.index');

    Route::get('/home', [App\Http\Controllers\HomeController::class, 'index'])->name('home');
    Route::get('/restore-games', [HomeController::class, 'restoreGames'])->name('games.restore');
    Route::post('/games/{game}/restore-playable', [HomeController::class, 'restorePlayable'])
        ->name('games.restore-playable');

    Route::controller(PlayerController::class)->group(function () {
        Route::get('players', 'index')->name('players.index');
        Route::get('players/create', 'create')->name('players.create'); // <- Move this above
        Route::get('players/{id}', 'show')->name('players.show');
        Route::post('players', 'store')->name('players.store');

         Route::get('players/{id}/edit', 'edit')->name('players.edit');
         Route::put('players/{id}', 'update')->name('players.update');
         Route::delete('players/{id}', 'destroy')->name('players.destroy');
    });
    Route::controller(PlayController::class)->group(function () {
        Route::get('play', 'index')->name('play.index');
        Route::get('play/create', 'create')->name('play.create'); // <- Move this above
        Route::get('play/global', 'indexGlobal')->name('play.global'); // <- Move this above {id}
        Route::get('play/global-ids', 'globalIds')->name('play.global-ids');
        Route::get('play/{id}', 'show')->name('play.show');
        Route::post('play', 'store')->name('play.store');

        Route::get('play/{id}/edit', 'edit')->name('play.edit');
        Route::put('play/{id}', 'update')->name('play.update');
        Route::delete('play/{id}', 'destroy')->name('play.destroy');
        Route::post('play/{id}/toggle-starter', 'toggleStarter')->name('play.toggle-starter');
        Route::post('play/bulk-toggle-starter', 'bulkToggleStarter')->name('play.bulk-toggle-starter');
        Route::post('play/bulk-destroy', 'bulkDestroy')->name('play.bulk-destroy');
    });
    Route::controller(LeagueController::class)->group(function () {
        Route::get('league', 'index')->name('league.index');
        Route::get('league/create', 'create')->name('league.create'); // <- Move this above
        Route::get('league/{id}/edit', 'edit')->name('league.edit');
        Route::put('league/{id}', 'update')->name('league.update');
        Route::post('league/{id}/transfer', 'transfer')->name('league.transfer');
        Route::get('league/{id}', 'show')->name('league.show');
        Route::post('league', 'store')->name('league.store');
    });

     Route::controller(UserController::class)->group(function () {
        Route::get('users', 'index')->name('users.index');
        Route::get('users/create', 'create')->name('users.create');
        Route::post('users', 'store')->name('users.store');
        Route::get('users/change-password/{user}', 'changePassword')->name('users.change-password');
        Route::post('users/{user}/update-password', [UserController::class, 'updatePassword'])
    ->name('users.update-password');
        Route::delete('users/{user}', 'destroy')->name('users.destroy');
        Route::get('users/{id}/approve', 'approve')->name('users.approve');
         Route::get('users/{id}/reject', 'reject')->name('users.reject');
         Route::post('users/{id}/reset-password', [UserController::class, 'adminResetPassword'])
          ->name('users.reset_password');


        Route::get('users/reset-all-passwords', [UserController::class, 'resetAllUserPasswords'])
          ->name('users.reset-all-passwords');



    });

    Route::controller(RoleController::class)->group(function () {
        Route::get('roles', 'index')->name('roles.index');
        Route::get('roles/create', 'create')->name('roles.create');
        Route::post('roles', 'store')->name('roles.store');
        Route::get('roles/{id}/edit', 'edit')->name('roles.edit');
        Route::put('roles/{id}', 'update')->name('roles.update');
        Route::delete('roles/{id}', 'destroy')->name('roles.destroy');
    });

    Route::controller(PermissionController::class)->group(function () {
        Route::get('permissions', 'index')->name('permissions.index');
        Route::get('permissions/create', 'create')->name('permissions.create');
        Route::post('permissions', 'store')->name('permissions.store');
        Route::get('permissions/{id}/edit', 'edit')->name('permissions.edit');
        Route::put('permissions/{id}', 'update')->name('permissions.update');
        Route::delete('permissions/{id}', 'destroy')->name('permissions.destroy');
    });

    Route::controller(UserPermissionController::class)->group(function () {
        Route::get('users/{user}/permissions', 'edit')->name('users.permissions.edit');
        Route::put('users/{user}/permissions', 'update')->name('users.permissions.update');
    });

    // subscription_access_override is the one thing a Head Coach must never
    // be able to grant themselves, so this must be stricter than
    // permission:role_permission.manage - head_coach already holds that via
    // the '*' wildcard (see RoleController's own scoping to Role::userType()
    // for why the wildcard is safe there but not here).
    //
    // This group's own `admin.panel` middleware is that boundary, and it is
    // the whole boundary: EnsureAdminPanelAccess -> canAccessAdminPanel()
    // admits the super_admin Spatie role or an address in
    // config('admin_panel.emails'), and a Head Coach is neither. The
    // allow list cannot be forged either - User::booted() refuses to write
    // an allow-listed address onto any account that is not already
    // super_admin.
    //
    // It used to carry role:super_admin on top of that. That role is created
    // by SuperAdminRoleSeeder; where the seeder has not run the role does
    // not exist, and Spatie's role middleware then refuses everyone, the
    // platform administrator included. These screens were unreachable on
    // such an environment.
    Route::controller(SubscriptionAdminWebController::class)->group(function () {
        Route::get('admin/subscriptions', 'index')->name('admin.subscriptions.index');
        Route::get('admin/subscriptions/settings', 'settingsForm')->name('admin.subscriptions.settings.edit');
        Route::put('admin/subscriptions/settings', 'updateSettings')->name('admin.subscriptions.settings.update');
        Route::get('admin/subscriptions/{id}', 'show')->name('admin.subscriptions.show');
        Route::post('admin/subscriptions/{id}/override', 'toggleOverride')->name('admin.subscriptions.override');
    });

    // Global feature flags. Gated by this group's own `admin.panel`
    // middleware and nothing further.
    //
    // It used to carry role:super_admin as well, copying the block above.
    // That was wrong: super_admin is an aspirational role created by
    // SuperAdminRoleSeeder, and on an environment where that seeder has not
    // run the role does not exist, so the check refuses everyone - including
    // the real administrator. The mechanism that actually authorises an
    // administrator here is EnsureAdminPanelAccess -> User::canAccessAdminPanel(),
    // which allows the super_admin role OR an address in
    // config('admin_panel.emails'). The second arm is what the live panel
    // runs on.
    //
    // admin.panel is strong enough on its own: it is neither a role check on
    // users.role (an enum of coaching types with no administrator value) nor
    // a permission check (head_coach holds Spatie's '*' wildcard, which
    // satisfies any permission). A coach has neither the role nor an
    // allow-listed address, so a coach is refused.
    Route::controller(AdminFeatureSettingsController::class)->group(function () {
        Route::get('admin/features', 'edit')->name('admin.features.settings.edit');
        Route::put('admin/features', 'update')->name('admin.features.settings.update');
    });

});
