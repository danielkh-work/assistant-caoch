<?php

namespace Tests\Feature;

use App\Models\ConfigurePlay;
use App\Models\League;
use App\Models\LeaguePlayOverride;
use App\Models\Play;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A Global Play tagged for 12 players fields a twelfth man an 11-player
 * league has no position for. These cover the league-facing side of that
 * rule: which Global Plays a league is shown, and what happens when a
 * request names one it was never shown.
 *
 * The admin-facing side (the create/edit dropdown and the position-count
 * cap) lives in PlayPlayerCountValidationTest.
 */
class GlobalPlayPlayerCountFilterTest extends TestCase
{
    use DatabaseTransactions;

    protected function givePlayPermissions(User $user): void
    {
        $user->syncPermissions(['play.view', 'play.create', 'play.edit', 'configure.manage']);
        if ($user->role === 'head_coach') {
            $user->givePermissionTo('play.delete');
        }
    }

    protected function makeLeague(User $owner, ?int $numberOfPlayers): League
    {
        $sportId = DB::table('sports')->insertGetId(['title' => 'Player Count Test Sport']);
        $league = new League();
        $league->user_id = $owner->id;
        $league->sport_id = $sportId;
        $league->league_rule_id = DB::table('league_rules')->value('id') ?? 1;
        $league->title = $numberOfPlayers ? "{$numberOfPlayers}-a-side League" : 'Untagged League';
        $league->number_of_team = 2;
        $league->number_of_players = $numberOfPlayers;
        $league->save();

        return $league;
    }

    protected function makeGlobalPlay(string $name, ?int $playerCount): Play
    {
        return Play::create(array_merge($this->playColumns($name), [
            'league_id' => null,
            'is_global' => true,
            'is_starter_play' => true,
            'player_count' => $playerCount,
            'created_by' => 'admin',
        ]));
    }

    protected function makeLeaguePlay(int $leagueId, string $name, ?int $playerCount): Play
    {
        return Play::create(array_merge($this->playColumns($name), [
            'league_id' => $leagueId,
            'is_global' => false,
            'player_count' => $playerCount,
        ]));
    }

    private function playColumns(string $name): array
    {
        return [
            'play_name' => $name, 'play_type' => 1, 'zone_selection' => 1,
            'min_expected_yard' => '0', 'max_expected_yard' => '0',
            'pre_snap_motion' => 1, 'play_action_fake' => 1,
            'possession' => 'offensive', 'video_path' => '',
        ];
    }

    private function headCoachFor(?int $numberOfPlayers): array
    {
        $hc = User::factory()->create(['role' => 'head_coach', 'status' => 'approved']);
        $this->givePlayPermissions($hc);

        return [$hc, $this->makeLeague($hc, $numberOfPlayers)];
    }

    private function listedPlayNames(int $leagueId): \Illuminate\Support\Collection
    {
        $response = $this->getJson('/api/upload-play-list?league_id=' . $leagueId);
        $response->assertStatus(200);

        return collect($response->json('data'))->pluck('play_name');
    }

    /** @test */
    public function an_eleven_player_league_sees_eleven_player_global_plays_and_not_twelve()
    {
        [$hc, $league] = $this->headCoachFor(11);

        $this->makeGlobalPlay('Global Eleven', 11);
        $this->makeGlobalPlay('Global Twelve', 12);

        Sanctum::actingAs($hc);
        $names = $this->listedPlayNames($league->id);

        $this->assertContains('Global Eleven', $names);
        $this->assertNotContains('Global Twelve', $names);
    }

    /** @test */
    public function a_twelve_player_league_sees_twelve_player_global_plays_and_not_eleven()
    {
        [$hc, $league] = $this->headCoachFor(12);

        $this->makeGlobalPlay('Global Eleven', 11);
        $this->makeGlobalPlay('Global Twelve', 12);

        Sanctum::actingAs($hc);
        $names = $this->listedPlayNames($league->id);

        $this->assertContains('Global Twelve', $names);
        $this->assertNotContains('Global Eleven', $names);
    }

    /** @test */
    public function legacy_untagged_global_plays_stay_visible_to_every_league()
    {
        $this->makeGlobalPlay('Legacy Untagged', null);

        foreach ([11, 12] as $count) {
            [$hc, $league] = $this->headCoachFor($count);
            Sanctum::actingAs($hc);

            $this->assertContains(
                'Legacy Untagged',
                $this->listedPlayNames($league->id),
                "An untagged global play should still be visible to a {$count}-a-side league."
            );
        }
    }

    /** @test */
    public function a_league_with_no_player_count_still_sees_every_global_play()
    {
        [$hc, $league] = $this->headCoachFor(null);

        $this->makeGlobalPlay('Global Eleven', 11);
        $this->makeGlobalPlay('Global Twelve', 12);
        $this->makeGlobalPlay('Legacy Untagged', null);

        Sanctum::actingAs($hc);
        $names = $this->listedPlayNames($league->id);

        $this->assertContains('Global Eleven', $names);
        $this->assertContains('Global Twelve', $names);
        $this->assertContains('Legacy Untagged', $names);
    }

    /** @test */
    public function a_leagues_own_plays_are_never_filtered_by_player_count()
    {
        [$hc, $league] = $this->headCoachFor(11);

        // Deliberately mis-tagged: the league owns it, so it stays on screen.
        // Filtering a coach's own saved play out from under them would be a
        // different change than the one asked for.
        $this->makeLeaguePlay($league->id, 'My Twelve Tagged Play', 12);
        $this->makeLeaguePlay($league->id, 'My Untagged Play', null);

        Sanctum::actingAs($hc);
        $names = $this->listedPlayNames($league->id);

        $this->assertContains('My Twelve Tagged Play', $names);
        $this->assertContains('My Untagged Play', $names);
    }

    /** @test */
    public function the_filter_applies_to_paginated_and_searched_results_too()
    {
        [$hc, $league] = $this->headCoachFor(11);

        $this->makeGlobalPlay('Sweep Eleven', 11);
        $this->makeGlobalPlay('Sweep Twelve', 12);

        Sanctum::actingAs($hc);

        // Pagination takes a different branch of index() than the plain list.
        $paginated = $this->getJson("/api/upload-play-list?league_id={$league->id}&page=1&per_page=100");
        $paginated->assertStatus(200);
        $paginatedNames = collect($paginated->json('data'))->pluck('play_name');
        $this->assertContains('Sweep Eleven', $paginatedNames);
        $this->assertNotContains('Sweep Twelve', $paginatedNames);

        // A search that matches both by name must still only return the one
        // this league can field.
        $searched = $this->getJson("/api/upload-play-list?league_id={$league->id}&search=Sweep");
        $searched->assertStatus(200);
        $searchedNames = collect($searched->json('data'))->pluck('play_name');
        $this->assertContains('Sweep Eleven', $searchedNames);
        $this->assertNotContains('Sweep Twelve', $searchedNames);
    }

    /** @test */
    public function a_non_starter_global_play_stays_hidden_regardless_of_player_count()
    {
        [$hc, $league] = $this->headCoachFor(11);

        $play = $this->makeGlobalPlay('Matching But Not Starter', 11);
        $play->is_starter_play = false;
        $play->save();

        Sanctum::actingAs($hc);

        $this->assertNotContains('Matching But Not Starter', $this->listedPlayNames($league->id));
    }

    /** @test */
    public function a_hidden_global_play_stays_hidden_even_when_the_player_count_matches()
    {
        [$hc, $league] = $this->headCoachFor(11);
        $play = $this->makeGlobalPlay('Hidden Match', 11);

        LeaguePlayOverride::create([
            'league_id' => $league->id,
            'global_play_id' => $play->id,
            'status' => 'hidden',
            'created_by_user_id' => $hc->id,
        ]);

        Sanctum::actingAs($hc);

        $this->assertNotContains('Hidden Match', $this->listedPlayNames($league->id));
    }

    /** @test */
    public function select_all_saves_exactly_the_plays_the_list_showed()
    {
        [$hc, $league] = $this->headCoachFor(11);

        $eleven = $this->makeGlobalPlay('Select Eleven', 11);
        $twelve = $this->makeGlobalPlay('Select Twelve', 12);
        $untagged = $this->makeGlobalPlay('Select Untagged', null);

        Sanctum::actingAs($hc);
        $response = $this->postJson('/api/configure-play', [
            'league_id' => $league->id,
            'matchId' => 4242,
            'select_all' => true,
        ]);
        $response->assertStatus(200);

        $savedIds = ConfigurePlay::where([
            'user_id' => $hc->id, 'league_id' => $league->id, 'match_id' => 4242,
        ])->pluck('play_id');

        $this->assertContains($eleven->id, $savedIds);
        $this->assertContains($untagged->id, $savedIds);
        $this->assertNotContains(
            $twelve->id,
            $savedIds,
            'Select All must not save a play the list filtered off the screen.'
        );
    }

    /** @test */
    public function posting_a_mismatched_global_play_id_directly_is_rejected()
    {
        [$hc, $league] = $this->headCoachFor(11);
        $twelve = $this->makeGlobalPlay('Direct Twelve', 12);

        Sanctum::actingAs($hc);
        $response = $this->postJson('/api/configure-play', [
            'league_id' => $league->id,
            'matchId' => 4343,
            'play_id' => [$twelve->id],
        ]);

        // This app's exception handler turns every API ValidationException
        // into a 422 carrying the first message under `message` - there is no
        // `errors` key to assert on, and the frontend interceptor reads
        // exactly this shape.
        $response->assertStatus(422);
        $this->assertStringContainsString('11-a-side', $response->json('message'));
        $this->assertStringContainsString('Direct Twelve', $response->json('message'));

        $this->assertSame(0, ConfigurePlay::where([
            'user_id' => $hc->id, 'league_id' => $league->id, 'match_id' => 4343,
        ])->count());
    }

    /** @test */
    public function posting_a_matching_or_untagged_global_play_id_directly_is_accepted()
    {
        [$hc, $league] = $this->headCoachFor(11);
        $eleven = $this->makeGlobalPlay('Direct Eleven', 11);
        $untagged = $this->makeGlobalPlay('Direct Untagged', null);

        Sanctum::actingAs($hc);
        $response = $this->postJson('/api/configure-play', [
            'league_id' => $league->id,
            'matchId' => 4444,
            'play_id' => [$eleven->id, $untagged->id],
        ]);

        $response->assertStatus(200);
        $this->assertSame(2, ConfigurePlay::where([
            'user_id' => $hc->id, 'league_id' => $league->id, 'match_id' => 4444,
        ])->count());
    }

    /** @test */
    public function restoring_a_mismatched_global_play_is_rejected()
    {
        [$hc, $league] = $this->headCoachFor(11);
        $twelve = $this->makeGlobalPlay('Restore Twelve', 12);

        LeaguePlayOverride::create([
            'league_id' => $league->id,
            'global_play_id' => $twelve->id,
            'status' => 'hidden',
            'created_by_user_id' => $hc->id,
        ]);

        Sanctum::actingAs($hc);
        $response = $this->postJson("/api/restore-global-play/{$twelve->id}", [
            'league_id' => $league->id,
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('11-a-side', $response->json('message'));

        // No assertion on the override row here on purpose: this app's
        // exception handler calls DB::rollback() on every API
        // ValidationException, which under DatabaseTransactions unwinds the
        // test's own transaction too. The refusal itself is what matters -
        // restore() throws before it touches the override row at all.
    }

    /**
     * An hmark image the `image` rule accepts without needing the GD
     * extension - fake()->image() draws a real PNG and needs GD, which this
     * machine doesn't have, while fake()->create() just declares the mime.
     */
    private function fakeHmark(string $name): UploadedFile
    {
        return UploadedFile::fake()->create($name, 10, 'image/jpeg');
    }

    private function uploadPlayPayload(int $leagueId, string $name, array $overrides = []): array
    {
        return array_merge([
            'play_name' => $name,
            'playType' => 'Pass',
            'league_id' => $leagueId,
            'play_type' => 1,
            'zone_selection' => 1,
            'min_expected_yard' => '0',
            'max_expected_yard' => '0',
            'target_offensive' => 1,
            'opposing_defensive' => 1,
            'pre_snap_motion' => 1,
            'play_action_fake' => 1,
            'possession' => 'offensive',
            'hmark_left' => $this->fakeHmark('left.jpg'),
            'hmark_center' => $this->fakeHmark('center.jpg'),
            'hmark_right' => $this->fakeHmark('right.jpg'),
        ], $overrides);
    }

    private function makeTeamGroup(int $leagueId, string $name, int $groupLevel): int
    {
        return DB::table('team_groups')->insertGetId([
            'team_id' => $this->makeTeam($leagueId),
            'league_id' => $leagueId,
            'group_name' => $name,
            'type' => 'offensive',
            'group_level' => $groupLevel,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeTeam(int $leagueId): int
    {
        return DB::table('league_teams')->insertGetId([
            'league_id' => $leagueId,
            'team_name' => 'Player Count Test Team',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @test */
    public function a_team_group_built_for_another_player_count_is_refused_on_upload()
    {
        Storage::fake('public');
        [$hc, $league] = $this->headCoachFor(11);
        $wrongGroup = $this->makeTeamGroup($league->id, 'Twelve Man Unit', 12);

        Sanctum::actingAs($hc);
        $response = $this->postJson('/api/uplaod-play', $this->uploadPlayPayload(
            $league->id,
            'Play With Mismatched Group',
            ['groups' => [$wrongGroup]]
        ));

        $response->assertStatus(422);
        $this->assertStringContainsString('Twelve Man Unit', $response->json('message'));
    }

    /** @test */
    public function a_team_group_matching_the_leagues_player_count_is_accepted_on_upload()
    {
        Storage::fake('public');
        [$hc, $league] = $this->headCoachFor(11);
        $rightGroup = $this->makeTeamGroup($league->id, 'Eleven Man Unit', 11);

        Sanctum::actingAs($hc);
        $response = $this->postJson('/api/uplaod-play', $this->uploadPlayPayload(
            $league->id,
            'Play With Matching Group',
            ['groups' => [$rightGroup]]
        ));

        $response->assertStatus(200);
    }

    /** @test */
    public function a_play_saved_through_the_api_inherits_its_leagues_player_count()
    {
        Storage::fake('public');
        [$hc, $league] = $this->headCoachFor(12);

        Sanctum::actingAs($hc);
        $this->postJson('/api/uplaod-play', $this->uploadPlayPayload($league->id, 'Inherits Twelve'))
            ->assertStatus(200);

        $this->assertSame(12, Play::where('play_name', 'Inherits Twelve')->value('player_count'));
    }

    /** @test */
    public function the_hidden_global_plays_list_only_offers_plays_this_league_could_restore()
    {
        [$hc, $league] = $this->headCoachFor(11);

        $eleven = $this->makeGlobalPlay('Hidden Eleven', 11);
        $twelve = $this->makeGlobalPlay('Hidden Twelve', 12);

        foreach ([$eleven, $twelve] as $play) {
            LeaguePlayOverride::create([
                'league_id' => $league->id,
                'global_play_id' => $play->id,
                'status' => 'hidden',
                'created_by_user_id' => $hc->id,
            ]);
        }

        Sanctum::actingAs($hc);
        $response = $this->getJson('/api/hidden-global-plays?league_id=' . $league->id);
        $response->assertStatus(200);

        $names = collect($response->json('data'))->pluck('play_name');
        $this->assertContains('Hidden Eleven', $names);
        $this->assertNotContains('Hidden Twelve', $names);
    }
}
