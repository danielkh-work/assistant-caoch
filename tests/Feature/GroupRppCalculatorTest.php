<?php

namespace Tests\Feature;

use App\Models\TeamGroup;
use App\Services\GroupRppCalculator;
use App\Services\MatchupAdvantageCandidate;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The candidate group-level RPP calculation, and the candidate signed matchup
 * term. Neither is wired into scoring; these tests exist so the proposal can
 * be judged on numbers rather than on description.
 */
class GroupRppCalculatorTest extends TestCase
{
    use DatabaseTransactions;

    private GroupRppCalculator $calc;

    private int $teamId;

    private int $otherTeamId;

    private int $leagueId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->calc = new GroupRppCalculator();

        $sportId = DB::table('sports')->insertGetId(['title' => 'Group RPP Sport']);
        $this->leagueId = DB::table('leagues')->insertGetId([
            'sport_id' => $sportId,
            'league_rule_id' => DB::table('league_rules')->value('id') ?? 1,
            'title' => 'Group RPP League',
            'number_of_team' => 2,
        ]);
        $this->teamId = DB::table('league_teams')->insertGetId([
            'league_id' => $this->leagueId, 'team_name' => 'Team A', 'type' => 1,
        ]);
        $this->otherTeamId = DB::table('league_teams')->insertGetId([
            'league_id' => $this->leagueId, 'team_name' => 'Team B', 'type' => 1,
        ]);
    }

    /**
     * @param  array<int,array{rpp?:mixed,ofp?:mixed}>  $specs
     * @return array<int,int>
     */
    private function players(array $specs, ?int $teamId = null, string $table = 'team_players'): array
    {
        $teamId ??= $this->teamId;
        $ids = [];

        foreach ($specs as $i => $spec) {
            $playerId = DB::table('players')->insertGetId(['name' => "GRP $i", 'speed' => 2]);
            $row = [
                'team_id' => $teamId,
                'player_id' => $playerId,
                'league_id' => $this->leagueId,
                'name' => "GRP $i",
                'type' => 'offence',
                'position' => 'offence',
                'speed' => 2,
            ];

            if ($table === 'team_players') {
                $row['size'] = 0;
                $row['strength'] = 0;
            }

            $row['rpp'] = array_key_exists('rpp', $spec) ? $spec['rpp'] : null;
            $row['ofp'] = array_key_exists('ofp', $spec) ? $spec['ofp'] : null;

            $ids[] = DB::table($table)->insertGetId($row);
        }

        return $ids;
    }

    /** @param array<int,int> $ids */
    private function group(array $ids, string $column = 'players', ?int $teamId = null): TeamGroup
    {
        return TeamGroup::create([
            'team_id' => $teamId ?? $this->teamId,
            'league_id' => $this->leagueId,
            'group_name' => 'Unit',
            'type' => 'offense',
            'group_level' => 11,
            'status' => 'inactive',
            $column => array_map(fn ($id) => ['id' => $id, 'positions' => null], $ids),
        ]);
    }

    // ── The average ─────────────────────────────────────────────

    public function test_the_average_is_the_mean_of_the_rated_members(): void
    {
        $ids = $this->players([['rpp' => 8], ['rpp' => 6], ['rpp' => 7]]);

        $result = $this->calc->forGroup($this->group($ids));

        $this->assertSame(7.0, $result['average_rpp']);
        $this->assertSame(21.0, $result['total_rpp']);
        $this->assertSame(3, $result['rated_players']);
        $this->assertSame(3, $result['assigned_players']);
        $this->assertTrue($result['fully_rated']);
        $this->assertSame(1.0, $result['rating_coverage']);
    }

    public function test_unrated_members_are_excluded_from_the_average_but_still_counted(): void
    {
        $ids = $this->players([['rpp' => 8], ['rpp' => 6], []]);

        $result = $this->calc->forGroup($this->group($ids));

        $this->assertSame(7.0, $result['average_rpp'], 'The unrated player must not drag the mean down.');
        $this->assertSame(2, $result['rated_players']);
        $this->assertSame(3, $result['assigned_players']);
        $this->assertSame(1, $result['unrated_players']);
        $this->assertFalse($result['fully_rated'], 'A partially rated group must not be presented as fully rated.');
        $this->assertEqualsWithDelta(0.6667, $result['rating_coverage'], 0.0001);
        $this->assertSame([$ids[2]], $result['unrated_player_ids']);
    }

    public function test_a_stored_zero_is_a_real_rating_and_is_averaged(): void
    {
        $ids = $this->players([['rpp' => 0], ['rpp' => 10]]);

        $result = $this->calc->forGroup($this->group($ids));

        $this->assertSame(5.0, $result['average_rpp'], 'A zero rating counts; it is not missing data.');
        $this->assertSame(2, $result['rated_players']);
        $this->assertTrue($result['fully_rated']);
    }

    public function test_a_group_with_no_ratings_reports_insufficient_data_not_zero(): void
    {
        $result = $this->calc->forGroup($this->group($this->players([[], [], []])));

        $this->assertNull($result['average_rpp'], 'An unrated group must not report 0.');
        $this->assertFalse($result['has_sufficient_data']);
        $this->assertSame('no_rated_players', $result['insufficient_reason']);
        $this->assertSame(0.0, $result['rating_coverage']);
    }

    public function test_an_empty_group_reports_insufficient_data(): void
    {
        $result = $this->calc->forGroup($this->group([]));

        $this->assertNull($result['average_rpp']);
        $this->assertFalse($result['has_sufficient_data']);
        $this->assertSame('no_players_assigned', $result['insufficient_reason']);
        $this->assertSame(0, $result['assigned_players']);
    }

    // ── Legacy ofp ──────────────────────────────────────────────

    public function test_a_legacy_ofp_rating_is_used_when_rpp_is_absent(): void
    {
        $ids = $this->players([['ofp' => 9], ['rpp' => 5]]);

        $result = $this->calc->forGroup($this->group($ids));

        $this->assertSame(7.0, $result['average_rpp'], 'ofp-only rows must not read as unrated.');
        $this->assertSame(2, $result['rated_players']);
    }

    public function test_rpp_wins_when_both_columns_hold_a_value(): void
    {
        $ids = $this->players([['rpp' => 4, 'ofp' => 10]]);

        $this->assertSame(4.0, $this->calc->forGroup($this->group($ids))['average_rpp']);
    }

    public function test_reading_ofp_does_not_rewrite_any_stored_value(): void
    {
        $ids = $this->players([['ofp' => 9]]);

        $this->calc->forGroup($this->group($ids));

        $row = DB::table('team_players')->where('id', $ids[0])->first();
        $this->assertSame('9', (string) $row->ofp, 'ofp must be left exactly as it was.');
        $this->assertNull($row->rpp, 'rpp must not be backfilled as a side effect of reading.');
    }

    public function test_a_blank_string_rating_counts_as_missing(): void
    {
        $ids = $this->players([['rpp' => ''], ['rpp' => 6]]);

        $result = $this->calc->forGroup($this->group($ids));

        $this->assertSame(6.0, $result['average_rpp']);
        $this->assertSame(1, $result['rated_players']);
    }

    // ── Contamination ───────────────────────────────────────────

    public function test_a_member_id_belonging_to_another_team_is_not_counted(): void
    {
        $mine = $this->players([['rpp' => 6]]);
        $theirs = $this->players([['rpp' => 10]], $this->otherTeamId);

        $result = $this->calc->forGroup($this->group([...$mine, ...$theirs]));

        $this->assertSame(6.0, $result['average_rpp'], "Another team's player must not reach this average.");
        $this->assertSame(1, $result['rated_players']);
        $this->assertSame(2, $result['assigned_players']);
        $this->assertSame($theirs, $result['unrated_player_ids']);
    }

    public function test_two_groups_on_one_team_do_not_bleed_into_each_other(): void
    {
        $a = $this->group($this->players([['rpp' => 2], ['rpp' => 4]]));
        $b = $this->group($this->players([['rpp' => 8], ['rpp' => 10]]));

        $this->assertSame(3.0, $this->calc->forGroup($a)['average_rpp']);
        $this->assertSame(9.0, $this->calc->forGroup($b)['average_rpp']);
    }

    public function test_a_practice_group_reads_the_practice_roster(): void
    {
        $ids = $this->players([['rpp' => 5], ['rpp' => 7]], null, 'practice_team_players');

        $result = $this->calc->forGroup($this->group($ids, 'practice_players'));

        $this->assertSame('practice_team_players', $result['roster_source']);
        $this->assertSame(6.0, $result['average_rpp']);
    }

    // ── Recalculation ───────────────────────────────────────────

    public function test_the_average_follows_a_change_of_assignment(): void
    {
        $ids = $this->players([['rpp' => 2], ['rpp' => 4], ['rpp' => 9]]);
        $group = $this->group([$ids[0], $ids[1]]);

        $this->assertSame(3.0, $this->calc->forGroup($group)['average_rpp']);

        $group->update(['players' => array_map(fn ($id) => ['id' => $id, 'positions' => null], $ids)]);

        $this->assertSame(5.0, $this->calc->forGroup($group->fresh())['average_rpp']);
    }

    public function test_the_average_follows_a_change_of_rating(): void
    {
        $ids = $this->players([['rpp' => 2], ['rpp' => 4]]);
        $group = $this->group($ids);

        $this->assertSame(3.0, $this->calc->forGroup($group)['average_rpp']);

        DB::table('team_players')->where('id', $ids[0])->update(['rpp' => '8']);

        $this->assertSame(6.0, $this->calc->forGroup($group)['average_rpp']);
    }

    // ── The signed matchup candidate ────────────────────────────

    public function test_the_signed_advantage_matches_the_worked_examples(): void
    {
        $candidate = new MatchupAdvantageCandidate();

        $this->assertSame(2.0, $candidate->advantage(8.0, 6.0));
        $this->assertSame(-2.0, $candidate->advantage(6.0, 8.0));
        $this->assertSame(0.0, $candidate->advantage(7.0, 7.0));
        $this->assertNull($candidate->advantage(null, 7.0));
        $this->assertNull($candidate->advantage(7.0, null));
        $this->assertNull($candidate->advantage(null, null));
    }

    public function test_the_candidate_separates_a_balanced_matchup_from_missing_data(): void
    {
        $candidate = new MatchupAdvantageCandidate();

        $balanced = $candidate->evaluate(7.0, 7.0);
        $this->assertSame(0.0, $balanced['advantage']);
        $this->assertTrue($balanced['has_sufficient_data']);
        $this->assertSame('balanced', $balanced['verdict']);

        $missing = $candidate->evaluate(7.0, null);
        $this->assertNull($missing['advantage'], 'Missing data must not collapse to the same 0 as a balanced matchup.');
        $this->assertFalse($missing['has_sufficient_data']);
        $this->assertSame('defense_not_rated', $missing['insufficient_reason']);
    }

    public function test_the_candidate_ranks_an_advantage_above_a_disadvantage(): void
    {
        $candidate = new MatchupAdvantageCandidate();

        $ahead = $candidate->advantage(6.0, 5.0);
        $behind = $candidate->advantage(3.0, 9.0);

        $this->assertGreaterThan($behind, $ahead, 'The live formula gets this backwards; the candidate must not.');
        $this->assertSame('advantage', $candidate->evaluate(6.0, 5.0)['verdict']);
        $this->assertSame('disadvantage', $candidate->evaluate(3.0, 9.0)['verdict']);
    }

    public function test_a_zero_rated_side_still_scores_rather_than_being_discarded(): void
    {
        $candidate = new MatchupAdvantageCandidate();

        $result = $candidate->evaluate(5.0, 0.0);

        $this->assertSame(5.0, $result['advantage'], 'A genuinely zero-rated defense is a large advantage, not a null result.');
        $this->assertTrue($result['has_sufficient_data']);
    }
}
