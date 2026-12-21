<?php

namespace Tests\Feature;

use App\Models\TeamGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A group may only be Active when its roster is exactly full.
 *
 * That rule is correct, but it used to be applied by quietly rewriting the
 * coach's requested status to 'inactive'. The save succeeded, the list
 * defaulted to the Active tab, and the group the coach had just created was
 * nowhere to be seen - the "groups disappear" complaint.
 *
 * The rule now refuses the request and explains what is missing. Saving the
 * same roster as Inactive is still allowed, because parking an unfinished
 * group is a legitimate thing to want.
 */
class TeamGroupStatusGuardTest extends TestCase
{
    use DatabaseTransactions;

    private User $coach;

    private int $teamId;

    private int $leagueId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->coach = User::factory()->create([
            'role' => 'head_coach',
            'status' => 'approved',
        ]);

        $sportId = DB::table('sports')->insertGetId(['title' => 'Group Guard Sport']);
        $this->leagueId = DB::table('leagues')->insertGetId([
            'sport_id' => $sportId,
            'league_rule_id' => DB::table('league_rules')->value('id') ?? 1,
            'title' => 'Group Guard League',
            'number_of_team' => 2,
            'user_id' => $this->coach->id,
        ]);
        $this->teamId = DB::table('league_teams')->insertGetId([
            'league_id' => $this->leagueId,
            'team_name' => 'Guard Team',
            'type' => 1,
        ]);

        Sanctum::actingAs($this->coach);
    }

    /** @return array<int,int> */
    private function playerIds(int $n): array
    {
        $ids = [];
        for ($i = 1; $i <= $n; $i++) {
            $playerId = DB::table('players')->insertGetId(['name' => "Guard P$i", 'speed' => 2]);
            $ids[] = DB::table('team_players')->insertGetId([
                'team_id' => $this->teamId,
                'player_id' => $playerId,
                'league_id' => $this->leagueId,
                'name' => "Guard P$i",
                'type' => 'offence',
                'size' => 0,
                'strength' => 0,
                'speed' => 2,
                'position' => 'offence',
            ]);
        }

        return $ids;
    }

    /** @param array<int,int> $ids */
    private function payload(array $ids, string $status, int $level = 11): array
    {
        return [
            'group_name' => 'Guard Group',
            'description' => null,
            'type' => 'offense',
            'group_level' => $level,
            'status' => $status,
            'player_ids' => $ids,
            'league_id' => $this->leagueId,
        ];
    }

    // ── Creating ────────────────────────────────────────────────

    public function test_active_is_refused_when_the_roster_is_short(): void
    {
        $response = $this->postJson("/api/teams/{$this->teamId}/groups", $this->payload($this->playerIds(5), 'active'));

        $response->assertStatus(422);
        $this->assertStringContainsString(
            'cannot be Active',
            (string) $response->json('message'),
            'The refusal must say the group cannot be activated.'
        );
        $this->assertSame(0, TeamGroup::where('team_id', $this->teamId)->count(), 'Nothing may be written when the request is refused.');
    }

    public function test_the_refusal_says_how_many_players_are_missing(): void
    {
        $response = $this->postJson("/api/teams/{$this->teamId}/groups", $this->payload($this->playerIds(8), 'active'));

        $message = (string) $response->json('message');
        $this->assertStringContainsString('8 of 11', $message, "Message was: {$message}");
        $this->assertStringContainsString('add 3 more players', $message, "Message was: {$message}");
    }

    public function test_the_refusal_is_phrased_for_a_single_missing_player(): void
    {
        $response = $this->postJson("/api/teams/{$this->teamId}/groups", $this->payload($this->playerIds(10), 'active'));

        $this->assertStringContainsString('add 1 more player.', (string) $response->json('message'));
    }

    public function test_an_overfull_roster_is_also_refused_and_says_to_remove_players(): void
    {
        $response = $this->postJson("/api/teams/{$this->teamId}/groups", $this->payload($this->playerIds(13), 'active'));

        $response->assertStatus(422);
        $this->assertStringContainsString('remove 2 players', (string) $response->json('message'));
    }

    public function test_a_short_roster_saves_fine_as_inactive(): void
    {
        $ids = $this->playerIds(5);

        $response = $this->postJson("/api/teams/{$this->teamId}/groups", $this->payload($ids, 'inactive'));

        $response->assertStatus(200);
        $group = TeamGroup::where('team_id', $this->teamId)->firstOrFail();
        $this->assertSame('inactive', $group->status);
        $this->assertCount(5, $group->players, 'Every assigned player must survive the save.');
    }

    public function test_a_full_roster_activates(): void
    {
        $response = $this->postJson("/api/teams/{$this->teamId}/groups", $this->payload($this->playerIds(11), 'active'));

        $response->assertStatus(200);
        $this->assertSame('active', TeamGroup::where('team_id', $this->teamId)->firstOrFail()->status);
    }

    public function test_the_rule_follows_the_chosen_segment_size(): void
    {
        $ids = $this->playerIds(7);

        $this->postJson("/api/teams/{$this->teamId}/groups", $this->payload($ids, 'active', 7))
            ->assertStatus(200);
        $this->assertSame('active', TeamGroup::where('team_id', $this->teamId)->firstOrFail()->status);
    }

    public function test_a_request_that_sends_no_status_is_not_refused(): void
    {
        // 'active' is only this controller's default here, not a coach's
        // decision, so there is nothing to defend and nothing to refuse.
        $response = $this->postJson("/api/teams/{$this->teamId}/groups", [
            'group_name' => 'No Status Sent',
            'type' => 'offense',
            'group_level' => 11,
            'player_ids' => $this->playerIds(3),
            'league_id' => $this->leagueId,
        ]);

        $response->assertStatus(200);
        $this->assertSame('inactive', TeamGroup::where('team_id', $this->teamId)->firstOrFail()->status);
    }

    public function test_an_empty_status_string_is_treated_as_no_status_sent(): void
    {
        $response = $this->postJson("/api/teams/{$this->teamId}/groups", $this->payload($this->playerIds(3), ''));

        $response->assertStatus(200);
    }

    // ── Updating ────────────────────────────────────────────────

    /**
     * Only the response is asserted here, deliberately.
     *
     * App\Exceptions\Handler::customException calls DB::rollback() on every
     * API validation failure - a transaction it did not open. Under
     * DatabaseTransactions that unwinds the test's own wrapper, so any row
     * created earlier in this test is gone by the time the refusal returns and
     * cannot be re-read. The guard throws before $group->update() is reached,
     * so nothing is written in any case; see
     * test_a_group_becomes_activatable_once_the_roster_is_completed for the
     * positive path over the same group.
     */
    public function test_updating_to_active_with_a_short_roster_is_refused(): void
    {
        $ids = $this->playerIds(11);
        $this->postJson("/api/teams/{$this->teamId}/groups", $this->payload($ids, 'active'))->assertStatus(200);
        $group = TeamGroup::where('team_id', $this->teamId)->firstOrFail();

        $response = $this->putJson("/api/groups/{$group->id}", $this->payload(array_slice($ids, 0, 4), 'active'));

        $response->assertStatus(422);
        $this->assertStringContainsString('4 of 11', (string) $response->json('message'));
    }

    public function test_a_group_becomes_activatable_once_the_roster_is_completed(): void
    {
        $ids = $this->playerIds(11);
        $short = array_slice($ids, 0, 6);

        $this->postJson("/api/teams/{$this->teamId}/groups", $this->payload($short, 'inactive'))->assertStatus(200);
        $group = TeamGroup::where('team_id', $this->teamId)->firstOrFail();
        $this->assertSame('inactive', $group->status);

        $this->putJson("/api/groups/{$group->id}", $this->payload($ids, 'active'))->assertStatus(200);

        $group->refresh();
        $this->assertSame('active', $group->status, 'Completing the roster must make the group activatable.');
        $this->assertCount(11, $group->players);
    }

    public function test_saving_a_short_roster_as_inactive_keeps_every_player(): void
    {
        $ids = $this->playerIds(11);
        $this->postJson("/api/teams/{$this->teamId}/groups", $this->payload($ids, 'active'))->assertStatus(200);
        $group = TeamGroup::where('team_id', $this->teamId)->firstOrFail();

        $short = array_slice($ids, 0, 9);
        $this->putJson("/api/groups/{$group->id}", $this->payload($short, 'inactive'))->assertStatus(200);

        $group->refresh();
        $this->assertSame('inactive', $group->status);
        $this->assertCount(9, $group->players);
    }
}
