<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\League;
use App\Services\RppFeature;
use App\Support\LeagueOwnership;
use Illuminate\Http\Request;

/**
 * Lets the dashboard ask what is switched on before it draws controls for it.
 *
 * Read is open to any signed-in user; writing is administrators only and lives
 * in the admin.panel group in routes/api.php - the same gate the Blade
 * administration panel uses (the super_admin role, or an address in
 * config('admin_panel.emails')).
 *
 * A permission gate would not do here: head_coach carries Spatie's '*'
 * wildcard, which satisfies any permission check. Nor would role:super_admin
 * on its own, which refuses everyone wherever that role has not been seeded.
 */
class FeatureFlagController extends Controller
{
    /** What this user's UI is allowed to offer. */
    public function index(Request $request)
    {
        return response()->json([
            'status' => STATUS_CODE_OK,
            'data' => [
                'rpp_feature_enabled' => RppFeature::enabled(),
                'rpp_default_mode' => RppFeature::DEFAULT_MODE,
            ],
        ], STATUS_CODE_OK);
    }

    /**
     * The effective mode for one league, with the flag already applied, so no
     * client has to re-implement the precedence rule.
     */
    public function leagueRppMode(Request $request, $leagueId)
    {
        $league = League::find($leagueId);

        if ($league === null) {
            return response()->json([
                'status' => 404,
                'message' => 'League not found.',
            ], 404);
        }

        // Scoped to the caller's own leagues. The reply is low-sensitivity -
        // a mode name - but there is no reason for one coach to be able to
        // enumerate another's configuration, and an unguarded id in a URL
        // tends to grow new callers.
        LeagueOwnership::assertLeagueOwnedByHeadCoach($league);

        return response()->json([
            'status' => STATUS_CODE_OK,
            'data' => [
                'league_id' => (int) $league->id,
                'rpp_feature_enabled' => RppFeature::enabled(),
                'stored_mode' => RppFeature::storedModeFor($league),
                'effective_mode' => RppFeature::effectiveModeFor($league),
                'rpp_active' => RppFeature::activeFor($league),
            ],
        ], STATUS_CODE_OK);
    }

    public function adminGet(Request $request)
    {
        return response()->json([
            'status' => STATUS_CODE_OK,
            'data' => ['rpp_feature_enabled' => RppFeature::enabled()],
        ], STATUS_CODE_OK);
    }

    public function adminUpdate(Request $request)
    {
        $data = $request->validate([
            'rpp_feature_enabled' => 'required|boolean',
        ]);

        RppFeature::setEnabled((bool) $data['rpp_feature_enabled'], $request->user()->id);

        return response()->json([
            'status' => STATUS_CODE_OK,
            'message' => 'Feature settings updated.',
            'data' => ['rpp_feature_enabled' => RppFeature::enabled()],
        ], STATUS_CODE_OK);
    }
}
