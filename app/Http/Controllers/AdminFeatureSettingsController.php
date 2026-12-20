<?php

namespace App\Http\Controllers;

use App\Models\League;
use App\Services\RppFeature;
use Illuminate\Http\Request;

/**
 * Super Admin screen for global feature flags.
 *
 * Separate from SubscriptionAdminWebController because RPP has nothing to do
 * with billing, but deliberately built on the same pieces: the SystemSetting
 * key/value store, the role:super_admin gate in routes/web.php, and the same
 * blade layout. No second settings mechanism.
 */
class AdminFeatureSettingsController extends Controller
{
    public function edit()
    {
        $rppEnabled = RppFeature::enabled();

        // Shown so the admin can see what flipping the switch will expose.
        $leaguesOptedIn = League::where('rpp_configuration', RppFeature::MODE_WITH)->count();
        $leaguesOptedOut = League::where('rpp_configuration', RppFeature::MODE_WITHOUT)->count();
        $leaguesUnset = League::whereNull('rpp_configuration')->count();

        return view('admin.features.settings', compact(
            'rppEnabled', 'leaguesOptedIn', 'leaguesOptedOut', 'leaguesUnset'
        ));
    }

    public function update(Request $request)
    {
        $request->validate([
            'rpp_feature_enabled' => 'sometimes|boolean',
        ]);

        $enabled = $request->boolean('rpp_feature_enabled');

        RppFeature::setEnabled($enabled, $request->user()->id);

        return redirect()->route('admin.features.settings.edit')
            ->with('success', $enabled
                ? 'RPP is now available. Leagues set to With RPP will start scoring with it.'
                : 'RPP is now switched off everywhere. League settings were kept and will apply again if you switch it back on.');
    }
}
