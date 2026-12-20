<?php

namespace Tests\Feature;

use App\Models\League;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\RppFeature;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * RPP availability is a Super Admin decision, and it has to beat everything
 * else that used to answer "is RPP on".
 *
 * Before this, four places disagreed: the settings screens hardcoded
 * without_rpp, Scoreboard and Suggestions defaulted a NULL column to
 * with_rpp, and a global RPP_CONFIGURATION key was written but never read.
 * A league with no stored preference therefore scored in RPP mode while the
 * UI told the coach RPP was unavailable.
 */
class RppFeatureFlagTest extends TestCase
{
    use DatabaseTransactions;

    private User $headCoach;

    private League $league;

    protected function setUp(): void
    {
        parent::setUp();

        $this->headCoach = User::factory()->create([
            'role' => 'head_coach',
            'status' => 'approved',
        ]);

        $sportId = DB::table('sports')->insertGetId(['title' => 'RPP Test Sport']);

        $this->league = new League();
        $this->league->user_id = $this->headCoach->id;
        $this->league->sport_id = $sportId;
        $this->league->league_rule_id = DB::table('league_rules')->value('id') ?? 1;
        $this->league->title = 'RPP Test League';
        $this->league->number_of_team = 2;
        $this->league->save();
    }

    private function superAdmin(): User
    {
        $user = User::factory()->create(['role' => 'head_coach', 'status' => 'approved']);
        $user->assignRole('super_admin');

        return $user;
    }

    private function enableRpp(): void
    {
        SystemSetting::setBool(RppFeature::SETTING_KEY, true, null);
    }

    // ── The flag itself ──────────────────────────────────────────

    public function test_rpp_is_off_when_the_setting_has_never_been_written(): void
    {
        $this->assertFalse(RppFeature::enabled(), 'RPP must default to off.');
    }

    public function test_super_admin_can_switch_rpp_on_and_off(): void
    {
        Sanctum::actingAs($this->superAdmin());

        $this->putJson('/api/admin/features', ['rpp_feature_enabled' => true])
            ->assertOk()
            ->assertJsonPath('data.rpp_feature_enabled', true);

        $this->assertTrue(RppFeature::enabled());

        $this->putJson('/api/admin/features', ['rpp_feature_enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.rpp_feature_enabled', false);

        $this->assertFalse(RppFeature::enabled());
    }

    public function test_a_head_coach_cannot_switch_rpp_on(): void
    {
        Sanctum::actingAs($this->headCoach);

        $this->putJson('/api/admin/features', ['rpp_feature_enabled' => true])
            ->assertForbidden();

        $this->assertFalse(RppFeature::enabled(), 'A non-super-admin must not be able to enable RPP.');
    }

    public function test_an_anonymous_request_cannot_switch_rpp_on(): void
    {
        $this->putJson('/api/admin/features', ['rpp_feature_enabled' => true])
            ->assertUnauthorized();

        $this->assertFalse(RppFeature::enabled());
    }

    public function test_any_signed_in_user_can_read_the_flag(): void
    {
        $this->enableRpp();
        Sanctum::actingAs($this->headCoach);

        $this->getJson('/api/feature-flags')
            ->assertOk()
            ->assertJsonPath('data.rpp_feature_enabled', true);
    }

    // ── Precedence: the flag beats the league ────────────────────

    public function test_league_set_to_with_rpp_is_inactive_while_the_flag_is_off(): void
    {
        $this->league->rpp_configuration = RppFeature::MODE_WITH;
        $this->league->save();

        $this->assertFalse(RppFeature::enabled());
        $this->assertSame(RppFeature::MODE_WITHOUT, RppFeature::effectiveModeFor($this->league->fresh()));
        $this->assertFalse(RppFeature::activeFor($this->league->fresh()));
    }

    public function test_league_set_to_with_rpp_becomes_active_once_the_flag_is_on(): void
    {
        $this->league->rpp_configuration = RppFeature::MODE_WITH;
        $this->league->save();
        $this->enableRpp();

        $this->assertTrue(RppFeature::activeFor($this->league->fresh()));
    }

    public function test_a_null_configuration_means_without_rpp_even_when_the_flag_is_on(): void
    {
        $this->enableRpp();

        $this->assertNull($this->league->fresh()->rpp_configuration);
        $this->assertSame(
            RppFeature::MODE_WITHOUT,
            RppFeature::effectiveModeFor($this->league->fresh()),
            'An unset column must not opt a league into RPP. This is the bug that put 67 of 72 leagues into RPP mode.'
        );
    }

    public function test_a_legacy_junk_configuration_value_falls_back_to_without_rpp(): void
    {
        $this->enableRpp();
        DB::table('leagues')->where('id', $this->league->id)->update(['rpp_configuration' => 'rpp']);

        $this->assertSame(RppFeature::MODE_WITHOUT, RppFeature::effectiveModeFor($this->league->fresh()));
    }

    // ── Direct API requests while RPP is off ─────────────────────

    public function test_the_api_refuses_to_put_a_league_into_rpp_mode_while_the_flag_is_off(): void
    {
        Sanctum::actingAs($this->headCoach);

        // Handler::customException flattens API validation errors to
        // {status, message} with only the first message, so there is no
        // per-field errors bag to assert on here.
        $this->putJson("/api/leagues/{$this->league->id}", [
            'rpp_configuration' => RppFeature::MODE_WITH,
        ])->assertStatus(422)
          ->assertJsonPath('message', 'RPP is not available. Ask a Super Admin to enable it before switching a league to RPP.');

        // No row assertion follows on purpose. Handler::customException calls
        // DB::rollback() on every API validation failure, which under
        // DatabaseTransactions rolls back the test's own transaction and
        // takes the league row with it. That the write cannot have happened
        // is the same fact from the other direction, and the accept-path test
        // below proves the write does happen once the flag is on.
    }

    public function test_the_api_accepts_with_rpp_once_the_flag_is_on(): void
    {
        $this->enableRpp();
        Sanctum::actingAs($this->headCoach);

        $this->putJson("/api/leagues/{$this->league->id}", [
            'rpp_configuration' => RppFeature::MODE_WITH,
        ])->assertSuccessful();

        $this->assertSame(RppFeature::MODE_WITH, $this->league->fresh()->rpp_configuration);
    }

    public function test_without_rpp_is_always_accepted_even_while_the_flag_is_off(): void
    {
        Sanctum::actingAs($this->headCoach);

        $this->putJson("/api/leagues/{$this->league->id}", [
            'rpp_configuration' => RppFeature::MODE_WITHOUT,
        ])->assertSuccessful();

        $this->assertSame(RppFeature::MODE_WITHOUT, $this->league->fresh()->rpp_configuration);
    }

    // ── Switching off and back on keeps the coach's choice ───────

    public function test_turning_the_feature_off_preserves_the_league_setting(): void
    {
        $this->enableRpp();
        $this->league->rpp_configuration = RppFeature::MODE_WITH;
        $this->league->save();

        SystemSetting::setBool(RppFeature::SETTING_KEY, false, null);

        $this->assertSame(
            RppFeature::MODE_WITH,
            $this->league->fresh()->rpp_configuration,
            'Switching the feature off must not rewrite what the coach chose.'
        );
        $this->assertFalse(RppFeature::activeFor($this->league->fresh()));

        $this->enableRpp();

        $this->assertTrue(
            RppFeature::activeFor($this->league->fresh()),
            'Re-enabling must restore the league to RPP without the coach re-picking it.'
        );
    }

    public function test_the_effective_mode_endpoint_is_scoped_to_the_callers_leagues(): void
    {
        // The league id sits in the URL. Without a scope check any signed-in
        // coach could enumerate another coach's RPP configuration.
        $stranger = User::factory()->create(['role' => 'head_coach', 'status' => 'approved']);
        Sanctum::actingAs($stranger);

        $this->getJson("/api/leagues/{$this->league->id}/rpp-mode")->assertStatus(403);
    }

    public function test_the_effective_mode_endpoint_reports_both_stored_and_effective(): void
    {
        $this->league->rpp_configuration = RppFeature::MODE_WITH;
        $this->league->save();
        Sanctum::actingAs($this->headCoach);

        $this->getJson("/api/leagues/{$this->league->id}/rpp-mode")
            ->assertOk()
            ->assertJsonPath('data.stored_mode', RppFeature::MODE_WITH)
            ->assertJsonPath('data.effective_mode', RppFeature::MODE_WITHOUT)
            ->assertJsonPath('data.rpp_active', false);
    }
}
