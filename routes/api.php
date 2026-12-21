<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\AssistantCoachController;
use App\Http\Controllers\Api\ConfigureController;
use App\Http\Controllers\Api\LeagueController;
use App\Http\Controllers\Api\DeviceController;
use App\Http\Controllers\Api\FormationController;
use App\Http\Controllers\Api\LogController;
use App\Http\Controllers\Api\MatchController;
use App\Http\Controllers\Api\PlayController;
use App\Http\Controllers\Api\PlayerController;
use App\Http\Controllers\Api\PlayGameModeController;
use App\Http\Controllers\Api\SportController;
use App\Http\Controllers\Api\SubscriptionPlanController;
use App\Http\Controllers\Api\SuggestionController;
use App\Http\Controllers\Api\TeamController;
use App\Http\Controllers\Api\PracticeTeamPlayerController;
use App\Http\Controllers\Api\GameController;
use App\Http\Responses\BaseResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\DefensivePlayController;
use App\Http\Controllers\Api\DefensivePlayParameterController;
use App\Http\Controllers\Api\BenchPlayerController;
use App\Http\Controllers\Api\BroadCastScoreController;
use App\Http\Controllers\Api\MatchPlaysController;
use App\Http\Controllers\Api\WordPressSubscriptionSyncController;
use App\Http\Controllers\Api\StripeWebhookController;
use App\Http\Controllers\Api\SubscriptionAdminController;
use App\Http\Controllers\QBController;
use App\Http\Controllers\PersionalGroupingController;

use App\Http\Controllers\Api\WebQrController;
use App\Http\Controllers\Api\ConfigurationController;




/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

// Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
//     return $request->user();

// });

// this data will add to the in the user controller
//  $headCoach = auth()->user(); // or User::find($headCoachId);

//     // 1. Create assistant coach user
//     $assistant = User::create([
//         'name' => $request->name,
//         'email' => $request->email,
//         'password' => bcrypt($request->password),
//         'role' => 'assistant_coach',
//         'head_coach_id' => $headCoach->id
//     ]);

//     // 2. Copy roles from head coach to assistant
//     $headCoachRoles = $headCoach->roles->pluck('name'); // use names, not IDs

//     $assistant->assignRole($headCoachRoles);




// use Illuminate\Support\Str;
// use Illuminate\Support\Facades\DB;

// Route::get('/api/mobile/generate-qr', function () {
//     $sessionId = Str::uuid(); // generate unique session ID

//     // Save in DB with status "pending"
//     DB::table('login_sessions')->insert([
//         'session_id' => $sessionId,
//         'status' => 'pending',
//         'created_at' => now(),
//     ]);

//     // The QR can contain a URL with session_id or just the session_id itself
//     return response()->json([
//         'qr_url' => url("/web-login?session_id={$sessionId}")
//     ]);
// });


Route::prefix('qb')->group(function () {

     Route::middleware(['auth:sanctum', 'permission:matchstart.scoreboard.edit'])->post('/scoreboard/broadcast', [BroadCastScoreController::class, 'scoreBoardBroadCastQB']);
     Route::middleware(['auth:sanctum', 'permission:matchstart.scoreboard.edit'])->post('/play/scoreboard/broadcast', [BroadCastScoreController::class, 'scoreBoardBroadCastPlay']);
    //Route::post('/scoreboard/broadcast', [BroadCastScoreController::class, 'scoreBoardBroadCastQB']);
});

// Device app endpoints (FOR APP)
Route::match(['get', 'post'], '/devices/login-with-code', [AuthController::class, 'loginDeviceWithCode']);

Route::get('/devices/logout/{id}', [WebQrController::class, 'logoutDeviceApplication']);
Route::get('/devices/session-status/{session_id}', [WebQrController::class, 'deviceSessionStatus']);
Route::get('/devices/active-match/{session_id}', [WebQrController::class, 'deviceActiveMatch']);

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/devices/update-info', [DeviceController::class, 'updateInfo']);
});


// Logout and change-password stay reachable even for a user whose
// subscription has lapsed - "do not block logout or subscription recovery
// flows" (Phase 4 spec section 5). Everything else below that genuinely
// needs an active subscription moves to the ensure.subscribed group.
Route::middleware(['auth:sanctum', 'ensure.active'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('change-password',[AuthController::class,'changePassword'])->name('password.change');

    // Read-only, and deliberately not behind ensure.subscribed: the dashboard
    // asks for these before it decides what controls to draw, including on
    // screens a lapsed account can still reach.
    Route::get('/feature-flags', [\App\Http\Controllers\Api\FeatureFlagController::class, 'index']);
    Route::get('/leagues/{leagueId}/rpp-mode', [\App\Http\Controllers\Api\FeatureFlagController::class, 'leagueRppMode']);
});

// Administrator subscription-override/settings management. Deliberately not
// behind ensure.subscribed - an administrator must be able to manage every
// account's override even if their own account has no subscription.
//
// Gated by admin.panel, not permission:subscription.override.manage -
// head_coach already holds Spatie's '*' wildcard permission (see
// UserTypeRolesSeeder's own comment on why: it's a catch-all for other
// permission-based middleware), which would satisfy ANY permission check,
// silently defeating a permission-based gate here. admin.panel is not a
// permission check, so it has no such wildcard escape hatch.
//
// Previously role:super_admin. That role comes from SuperAdminRoleSeeder and
// does not exist on an environment where the seeder has not run, so the gate
// refused every caller including the platform administrator. admin.panel
// (super_admin role OR an address in config('admin_panel.emails')) admits the
// administrator and still refuses every coach. ensure.active stays, so a
// suspended or unapproved account is refused before it gets here.
Route::middleware(['auth:sanctum', 'ensure.active', 'admin.panel'])->group(function () {
    Route::get('/admin/subscriptions/head-coaches', [SubscriptionAdminController::class, 'listHeadCoaches']);
    Route::patch('/admin/subscriptions/head-coaches/{id}/override', [SubscriptionAdminController::class, 'updateOverride']);
    Route::get('/admin/subscriptions/settings', [SubscriptionAdminController::class, 'getSettings']);
    Route::put('/admin/subscriptions/settings', [SubscriptionAdminController::class, 'updateSettings']);
});

// Switching RPP on or off for the whole product is an administrator action,
// so it uses the same gate the administration panel itself uses:
// EnsureAdminPanelAccess -> User::canAccessAdminPanel(), which allows the
// super_admin Spatie role OR an address listed in config('admin_panel.emails').
//
// Not role:super_admin, which is what this block used to sit inside. That role
// is created by SuperAdminRoleSeeder and does not exist on an environment
// where the seeder has not run, so the check refuses everyone, the real
// administrator included. Not a permission check either: head_coach is seeded
// with Spatie's '*' wildcard and would satisfy any permission. admin.panel is
// the only one of the three that both admits the real administrator and
// refuses a coach.
Route::middleware(['auth:sanctum', 'ensure.active', 'admin.panel'])->group(function () {
    Route::get('/admin/features', [\App\Http\Controllers\Api\FeatureFlagController::class, 'adminGet']);
    Route::put('/admin/features', [\App\Http\Controllers\Api\FeatureFlagController::class, 'adminUpdate']);
});

Route::middleware(['auth:sanctum', 'ensure.active', 'ensure.subscribed'])->group(function () {
    Route::post('userUpdate',[AuthController::class,'userUpdate']);
    Route::post('save-sport',[AuthController::class,'saveSport']);
    Route::get('assistant-coaches', [AssistantCoachController::class, 'index'])->name('assistant-coaches.index')->middleware('permission:assistant_coach.view');
    Route::post('assistant-coaches', [AssistantCoachController::class, 'store'])->name('assistant-coaches.store')->middleware('permission:assistant_coach.manage');
    Route::get('assistant-coaches/{id}', [AssistantCoachController::class, 'show'])->name('assistant-coaches.show')->middleware('permission:assistant_coach.view');
    Route::put('assistant-coaches/{id}', [AssistantCoachController::class, 'update'])->name('assistant-coaches.update')->middleware('permission:assistant_coach.manage');
    Route::patch('assistant-coaches/{id}/status', [AssistantCoachController::class, 'updateStatus'])->name('assistant-coaches.update-status')->middleware('permission:assistant_coach.manage');
    Route::delete('assistant-coaches/{id}', [AssistantCoachController::class, 'destroy'])->name('assistant-coaches.destroy')->middleware('permission:assistant_coach.manage');


    Route::get('/sport',[SportController::class,'sport'])->name('sport');

    //  Leaque
    Route::post('/leaque-create',[SportController::class,'store'])->name('league.create')->middleware('permission:league.create');
    Route::get('/leaque',[SportController::class,'league'])->name('leaque')->middleware('permission:league.view');
    Route::get('/leaque-view/{id}',[SportController::class,'leagueView'])->name('leagueView')->middleware('permission:league.view');
    Route::post('/leaque-update/{id}',[SportController::class,'leagueUpdate'])->name('leagueUpdate')->middleware('permission:league.edit');
    Route::post('/update-leagueplayers/{id}',[SportController::class,'updateNumberOfPlayers'])->name('leagueUpdate')->middleware('permission:league.edit');
    Route::post('/leaque-update-points/{id}',[SportController::class,'leagueUpdatePoints'])->middleware('permission:league.edit');


    Route::get('/leaque-rule',[SportController::class,'leagueRule'])->name('leaque-rule')->middleware('permission:league.view');

    Route::post('/add-player',[PlayerController::class,'store'])->name('add.player')->middleware('permission:player.create');
    Route::post('/add-open-player',[PlayerController::class,'addOpenPlayer'])->middleware('permission:player.create');

    Route::post('/bench-players', [BenchPlayerController::class, 'store']);
    Route::put('/bench/{id}/update', [BenchPlayerController::class, 'rppUpdate']);

    Route::post('/shuffle-players', [BenchPlayerController::class, 'shufflePlayers']);
    Route::post('/opponent-bench-player-store', [BenchPlayerController::class, 'opponentBenchPlayerStore']);
    Route::get('/bench-players/{gameId}/{teamId}', [BenchPlayerController::class, 'index']);
    Route::get('/bench-players_count/{gameId}', [BenchPlayerController::class, 'getCount']);
    Route::get('/bench-opponent-players/{gameId}/{teamId}', [BenchPlayerController::class, 'getOpponentBenchPlayers']);
    Route::post('/create-my-team-play-mode', [BenchPlayerController::class, 'createMyTeamForPlayMode']);
    Route::post('/create-opponent-team-play-mode', [BenchPlayerController::class, 'createOpponentTeamForPlayMode']);
    Route::post('/add-opponent-package', [BenchPlayerController::class, 'addOpponentPackage']);
     Route::get('/get-opponent-packages/{gameId}/{teamId}', [BenchPlayerController::class, 'getOpponentTeamPackages']);

    Route::put('/update-player/{id}',[PlayerController::class,'update'])->name('update.player')->middleware('permission:player.edit');
    Route::put('/update-practice-player/{id}',[PlayerController::class,'updatePracticePlayer'])->name('update.practiceplayer')->middleware('permission:player.edit');
    Route::put('/team-players/{id}/ofp', [PlayerController::class, 'updateOFP'])->middleware('permission:player.edit');
    Route::get('/player-list',[PlayerController::class,'list'])->name('player.list')->middleware('permission:player.view');
    Route::post('/update-player/{id}',[PlayerController::class,'update'])->name('player.update')->middleware('permission:player.edit');
    Route::get('/delete-player/{id}/{team_id}',[PlayerController::class,'delete'])->name('player.delete')->middleware('permission:player.delete');
    Route::get('/delete-player-only/{id}/{team_id}',[PlayerController::class,'deletePlayer'])->name('player.delete.only')->middleware('permission:player.delete');

    Route::get('/view-player/{id}',[PlayerController::class,'view'])->name('player.view')->middleware('permission:player.view');

    Route::get('/dashboard',[SportController::class,'dashboard'])->name('dashboard');

    // Formation
    Route::post('/create-formation',[FormationController::class,'store'])->name('create-formation')->middleware('permission:formation.create');
    Route::get('/formation-view/{id}',[FormationController::class,'view'])->name('formation-view')->middleware('permission:formation.view');
    Route::get('/formation-list',[FormationController::class,'list'])->name('formation-list')->middleware('permission:formation.view');
    Route::post('/update-formation/{id}',[FormationController::class,'update'])->name('update-formation')->middleware('permission:formation.edit');
    Route::get('/delete-formation/{id}',[FormationController::class,'delete'])->middleware('permission:formation.delete');

    //profile
    Route::get('view-profile',[AuthController::class,'viewProfile'])->name('view-profile');
    Route::post('profile-update',[AuthController::class,'profileUpdate'])->name('profile-update');

    // upload Play
    Route::post('/uplaod-play',[PlayController::class,'store'])->name('uplaod-play')->middleware('permission:play.create');
    Route::post('/play-offensive-target-store',[PlayController::class,'playOffenseTargetStore'])->name('uplaod-play')->middleware('permission:play.edit');
    Route::get('/get-play-offensive-target/{id}',[PlayController::class,'getOffensiveTargetsByPlay'])->name('uplaod-play')->middleware('permission:play.view');

    Route::get('/upload-play-list',[PlayController::class,'index'])->name('upload-play-list')->middleware('permission:play.view');
    Route::get('/match-plays', [MatchPlaysController::class, 'index'])->middleware('permission:play.view');
    Route::get('/delete-play/{id}',[PlayController::class,'delete'])->name('delete-play')->middleware('permission:play.delete');
    Route::post('/restore-global-play/{id}',[PlayController::class,'restore'])->middleware('permission:play.delete');
    Route::get('/hidden-global-plays',[PlayController::class,'hiddenGlobalPlays'])->middleware('permission:play.view');
    Route::get('/get-offense-target-play/{id}',[PlayController::class,'getTargetOffensePosition'])->name('delete-play')->middleware('permission:play.view');
    Route::get('/edit-play/{id}',[PlayController::class,'editPlay'])->name('edit-play')->middleware('permission:play.view');
    Route::get('/duplicate-play/{id}',[PlayController::class,'duplicatePlay'])->name('edit-play')->middleware('permission:play.duplicate');
    Route::get('/delete-play-results/{id}', [PlayController::class, 'deletePlayResults'])->middleware('permission:play.delete');



    Route::post('/update-play/{id}',[PlayController::class,'update'])->name('update-play')->middleware('permission:play.edit');

    Route::get('/offensive-positions', [PlayController::class, 'getOffensivePositions'])->name('offensive-positions');
    Route::get('/defensive-positions', [PlayController::class, 'getDefensivePositions'])->name('defensive-positions');
    Route::get('/play-results', [PlayController::class, 'getPlayResult'])->middleware('permission:play.view');

    Route::post('/play-results-add', [PlayController::class, 'addPlayResult']);



    // Team
    Route::post('create-team',[TeamController::class,'store'])->middleware('permission:team.create');
    Route::get('team-list',[TeamController::class,'index'])->middleware('permission:team.view');
    Route::get('view-team/{id}',[TeamController::class,'view'])->middleware('permission:team.view');
    Route::get('team/{id}/players-paginated', [TeamController::class, 'paginatedTeamPlayers'])->middleware('permission:team.view');
    Route::get('practice-team/{id}/players-paginated', [TeamController::class, 'paginatedPracticeTeamPlayers'])->middleware('permission:team.view');
    Route::get('practice-team-list/{id}',[TeamController::class,'practiceTeamList'])->middleware('permission:team.view');

    Route::post('practice-update-team/{id}',[PracticeTeamPlayerController::class,'update'])->middleware('permission:team.edit');
    Route::post('update-team/{id}',[TeamController::class,'update'])->middleware('permission:team.edit');
    Route::get('team-list-by-league/{id}',[TeamController::class,'teamListByLeague'])->middleware('permission:team.view');
    Route::get('team-list-by-play-mode/{id}',[TeamController::class,'teamListForPlayMode'])->middleware('permission:team.view');

    Route::post('/configure-player',[ConfigureController::class,'store'])->middleware('permission:configure.manage');
    Route::post('/configure-player-visiting',[ConfigureController::class,'storevisiting'])->middleware('permission:configure.manage');
    Route::get('/configure-player-view',[ConfigureController::class,'view'])->middleware('permission:configure.manage');

    Route::post('/configure-formation',[ConfigureController::class,'configureFormation'])->middleware('permission:configure.manage');
    Route::get('/configure-formation-view',[ConfigureController::class,'configureFormationView'])->middleware('permission:configure.manage');

    Route::post('/configure-play',[ConfigureController::class,'configurePlay'])->middleware('permission:configure.manage');
    Route::post('/configure-defensive-play',[ConfigureController::class,'configureDefensivePlay'])->middleware('permission:configure.manage');
    Route::get('/configure-play-view',[ConfigureController::class,'configurePlayView'])->middleware('permission:configure.manage');
    Route::get('/configure-defensive-play-view',[ConfigureController::class,'configurePlayDefensiveView'])->middleware('permission:configure.manage');
    // Route::post('/defensive-plays', [DefensivePlayController::class, 'store']);
    Route::post('/defensive-plays', [DefensivePlayController::class, 'store'])->middleware('permission:defensive_play.create');
    Route::post('/defensive-plays-parameters', [DefensivePlayParameterController::class, 'store'])->middleware('permission:defensive_play_parameter.create');
    Route::get('/defensive-plays-parameters/{id}', [DefensivePlayParameterController::class, 'index'])->middleware('permission:defensive_play_parameter.view');
    Route::get('/delete-defensive-play/{id}', [DefensivePlayController::class, 'delete'])->middleware('permission:defensive_play.delete');
    Route::get('/delete-play-parameters/{id}', [DefensivePlayParameterController::class, 'delete'])->middleware('permission:defensive_play_parameter.delete');
    Route::get('/edit-defensive-play-parameter/{id}', [DefensivePlayParameterController::class, 'edit'])->middleware('permission:defensive_play_parameter.view');
    Route::put('/update-defensive-play-parameter/{id}',[DefensivePlayParameterController::class,'update'])->name('update.defensive-player')->middleware('permission:defensive_play_parameter.edit');
    Route::get('/upload-defensive-play-list',[DefensivePlayController::class,'index'])->name('upload-play-list')->middleware('permission:defensive_play.view');
    Route::get('/edit-defensive-play/{id}',[DefensivePlayController::class,'editDefensivePlay'])->name('edit-defensive-play')->middleware('permission:defensive_play.view');
    Route::post('/update-defensive-play/{id}',[DefensivePlayController::class,'update'])->name('update.defensive-player')->middleware('permission:defensive_play.edit');
    Route::get('/duplicate-defensive-play/{id}',[DefensivePlayController::class,'duplicateDefensivePlay'])->name('edit-play')->middleware('permission:defensive_play.duplicate');
    Route::controller(GameController::class)->group(function () {
            Route::get('/games/id', 'index')->middleware('permission:game.view');
            Route::post('/games', 'store')->middleware('permission:game.create');
            Route::post('/games/{id}/duplicate', 'duplicate')->middleware('permission:game.duplicate');
            Route::get('/game/{id}', 'show')->middleware('permission:game.view');
            Route::get('/game/{id}/opponents_my', 'getOpponentMyTeamPlayers')->middleware('permission:game.view');
            Route::get('/leagues/{leagueId}/opponent-teams', 'opponentTeams')->middleware('permission:game.view');
            Route::get('/leagues/{leagueId}/scheduled-dates', 'scheduledDatesByLeague')->middleware('permission:game.view');
            Route::get('/games/league/{leagueId}', 'getByLeague')->middleware('permission:game.view');
            Route::get('/leagues-upcoming-matches', 'leaguesUpcomingMatches')->middleware('permission:game.view');
            Route::post('/penalities', 'Penalities')->middleware('permission:matchstart.penalty.manage');
            Route::get('/penalty-list', 'penaltyList')->middleware('permission:matchstart.penalty.manage');
            Route::get('/delete-game/{id}','delete')->middleware('permission:game.delete');
    });

    Route::controller(SubscriptionPlanController::class)->group(function () {
        Route::get('/subscription-plan', 'subscriptionPlan');
        Route::post('/addSubscription', 'addSubscription');
        Route::post('/updateSubscription', 'updateSubscription');
        Route::get('/cancel-subscription', 'cancelSubscription');
        Route::get('/getPlane','getPlane');
    });

    Route::controller(PlayGameModeController::class)->group(function () {
       Route::post('/start-game-mode', 'startGameGode')->middleware('permission:matchstart.scoreboard.edit');
       Route::post('/add-points-update-state', 'addPoints')->middleware('permission:matchstart.scoreboard.edit');
       Route::post('/add-play-game-log', 'addPointsObject')->middleware('permission:matchstart.scoreboard.edit');

    });

   Route::post('/play/show-yardage/assistant-coach', [BroadCastScoreController::class, 'yardagePlaytoAssistant'])->middleware('permission:matchstart.scoreboard.edit');
   Route::post('/assistant-coach/system-suggestion/broadcast', [BroadCastScoreController::class, 'systemSuggestionToHeadCoach'])->middleware('permission:matchstart.system_suggestion.use');
   Route::post('/scoreboard/broadcast', [BroadCastScoreController::class, 'scoreBoardBroadCast'])->middleware('permission:matchstart.scoreboard.edit');
   Route::post('/practice/scoreboard/broadcast', [BroadCastScoreController::class, 'practiceScoreBoardBroadCast'])->middleware('permission:matchstart.scoreboard.edit');
   Route::post('logout-qb', [WebQrController::class, 'logoutQb'])->middleware('permission:qb.manage');
   Route::get('/scoreboard', [BroadCastScoreController::class, 'getWebSocketScoreBoard'])->middleware('permission:matchstart.scoreboard.view');
   Route::get('/practice-scoreboard', [BroadCastScoreController::class, 'getPracticeWebSocketScoreBoard'])->middleware('permission:matchstart.scoreboard.view');
   Route::get('/delete-scoreboard/{gameId}',[BroadCastScoreController::class,'delete'])->name('deleteScoreBoard')->middleware('permission:matchstart.scoreboard.edit');
   Route::get('/practice/delete-scoreboard/{gameId}',[BroadCastScoreController::class,'deletePractice'])->name('deletePracticeScoreBoard')->middleware('permission:matchstart.scoreboard.edit');

  Route::post('/persional-groups', [PersionalGroupingController::class, 'storeAllGroups'])->middleware('permission:team_group.create');
  Route::post('/personal-groupings/{group}/plays/sync', [PersionalGroupingController::class, 'syncPlays'])->middleware('permission:team_group.edit');
  Route::post('/update/{group}/group', [PersionalGroupingController::class, 'updateGroup'])->middleware('permission:team_group.edit');


  // routes/api.php
  Route::get('/personal-groupings/{group}/plays', [PersionalGroupingController::class, 'getPlays'])->middleware('permission:team_group.view');
  Route::get('/personal-groupings/{group}/roster-repair-missing', [PersionalGroupingController::class, 'rosterRepairMissing'])->middleware('permission:team_group.view');
  Route::get('/delete/{group}/group', [PersionalGroupingController::class, 'deleteGroup'])->middleware('permission:team_group.delete');

  Route::get('/persional-groups-players', [PersionalGroupingController::class, 'getGroupsByTeamAndGame'])->middleware('permission:team_group.view');

  // Team Groups
  Route::get('/teams/{teamId}/groups', [\App\Http\Controllers\TeamGroupController::class, 'index'])->whereNumber('teamId')->middleware('permission:team_group.view');
  Route::post('/teams/{teamId}/groups', [\App\Http\Controllers\TeamGroupController::class, 'store'])->whereNumber('teamId')->middleware('permission:team_group.create');
  Route::put('/groups/{id}', [\App\Http\Controllers\TeamGroupController::class, 'update'])->whereNumber('id')->middleware('permission:team_group.edit');
  Route::delete('/groups/{id}', [\App\Http\Controllers\TeamGroupController::class, 'destroy'])->whereNumber('id')->middleware('permission:team_group.delete');
  Route::get('/teams/{teamId}/players', [\App\Http\Controllers\TeamGroupController::class, 'players'])->whereNumber('teamId')->middleware('permission:team_group.view');
  Route::post('/games/{gameId}/import-team-groups', [\App\Http\Controllers\TeamGroupController::class, 'importToGame'])->whereNumber('gameId')->middleware('permission:team_group.create');


   Route::prefix('leagues')->group(function () {
        Route::prefix('/{league}/matches')->group(function () {
            Route::get('/', [MatchController::class, 'index'])->middleware('permission:game.view');
            Route::put('/{match}/', [MatchController::class, 'update'])->middleware('permission:game.edit');
            Route::prefix('/{match}/logs')->group(function () {
                Route::get('/', [LogController::class, 'index'])->middleware('permission:game.view');
                Route::patch('/{log}/players', [LogController::class, 'updatePlayers'])->middleware('permission:game.edit');
            });
        });
    });

    Route::prefix('leagues')->group(function () {
        Route::put('/{league}', [LeagueController::class, 'update'])->middleware('permission:league.edit');
        Route::get('/{league}/get-suggested-plays', [SuggestionController::class, 'getSuggestedPlays'])->middleware('permission:matchstart.system_suggestion.use');

        // Device Management
        Route::prefix('/{league}/devices')->group(function () {
            Route::get('/', [DeviceController::class, 'index'])->middleware('permission:device.view');
            Route::post('/', [DeviceController::class, 'store'])->middleware('permission:device.manage');
            Route::put('/{device}', [DeviceController::class, 'update'])->middleware('permission:device.manage');
            Route::delete('/{device}', [DeviceController::class, 'destroy'])->middleware('permission:device.manage');
            Route::post('/{device}/scan-qr', [DeviceController::class, 'scanQr'])->middleware('permission:device.manage');
            Route::post('/{device}/logout', [DeviceController::class, 'logout'])->middleware('permission:device.manage');
        });
    });

    Route::get('/configurations', [ConfigurationController::class, 'index']);
    Route::post('/configurations', [ConfigurationController::class, 'store']);
    Route::put('/configurations', [ConfigurationController::class, 'update']);
    Route::get('/configurations/{key}', [ConfigurationController::class, 'show']);
});

// start-game-mode
// Public dashboard self-registration is disabled: accounts are provisioned
// from a verified WordPress subscription purchase instead (see
// WordPressUserProvisioningService / WordPressSubscriptionSyncController).
// Route::post('/register', [AuthController::class, 'register']);
// Route::post('/signup-request', [AuthController::class, 'signupRequest']);
Route::post('/integrations/wordpress/subscription', [WordPressSubscriptionSyncController::class, 'sync'])
    ->middleware(['verify.wordpress.secret', 'throttle:30,1']);

// Stripe's own webhook - authenticated purely by Stripe-Signature (see
// StripeWebhookController), a different trust channel than the WordPress
// shared secret above, so no verify.wordpress.secret here.
Route::post('/integrations/stripe/webhook', [StripeWebhookController::class, 'handle'])
    ->middleware('throttle:120,1');
Route::post('/login', [AuthController::class, 'login']);
// admin.panel, not permission:pending_user.approve. UserTypeRolesSeeder
// grants head_coach every permission in the system, so a permission check is
// no boundary at all against a coach - and approving a pending signup is a
// platform action, not a coaching one. Head Coach subordinate management runs
// through add-qb / AssistantCoachController and is unaffected.
//
// Was role:super_admin, which refuses everyone wherever that role has not
// been seeded. ensure.active added to match every other administrative API
// route: without it a suspended or unapproved administrator could still
// approve signups and trigger their verification emails.
Route::get('/approve-user/{id}', [AuthController::class, 'approveUser'])
    ->middleware(['auth:sanctum', 'ensure.active', 'admin.panel']);
Route::post('/verify-code', [AuthController::class, 'verifyCode']);
Route::post('/forget-password',[AuthController::class,'forgotPassword'])->name('forget.change');
Route::post('/reset-password', [AuthController::class, 'resetPassword'])->name('password.reset');
