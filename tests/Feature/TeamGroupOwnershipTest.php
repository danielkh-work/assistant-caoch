<?php

namespace Tests\Feature;

use App\Models\LeagueTeam;
use App\Models\TeamGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Personnel groups belong to a team, a team to a league, and a league to a
 * head coach. None of the group endpoints used to check that chain.
 *
 * Verified against the running application before the fix: a signed-in coach
 * could list another coach's groups, rename one, and delete it - all by id,
 * all returning 200. The permission middleware is no defence, because
 * head_coach holds Spatie's '*' wildcard and so satisfies team_group.edit and
 * team_group.delete for every coach in the system.
 */
class TeamGroupOwnershipTest extends TestCase
{
    use DatabaseTransactions;

    private User $owner;

    private User $stranger;

    private int $ownTeam;

    private int $strangerTeam;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['role' => 'head_coach', 'status' => 'approved']);
        $this->stranger = User::factory()->create(['role' => 'head_coach', 'status' => 'approved']);

        $this->ownTeam = $this->teamFor($this->owner);
        $this->strangerTeam = $this->teamFor($this->stranger);
    }

    private function teamFor(User $user): int
    {
        $sportId = DB::table('sports')->insertGetId(['title' => 'Ownership Sport']);
        $leagueId = DB::table('leagues')->insertGetId([
            'sport_id' => $sportId,
            'league_rule_id' => DB::table('league_rules')->value('id') ?? 1,
            'title' => 'Ownership League',
            'number_of_team' => 2,
            'user_id' => $user->id,
        ]);

        return (int) LeagueTeam::forceCreate([
            'team_name' => 'Squad', 'league_id' => $leagueId, 'type' => 1, 'is_practice' => 0,
        ])->id;
    }

    private function groupOn(int $teamId): TeamGroup
    {
        return TeamGroup::forceCreate([
            'team_id' => $teamId,
            'group_name' => 'Their Unit',
            'type' => 'offense',
            'group_level' => 11,
            'status' => 'inactive',
            'players' => null,
        ]);
    }

    private function payload(): array
    {
        return [
            'group_name' => 'Hijacked',
            'type' => 'offense',
            'group_level' => 11,
            'player_ids' => [],
        ];
    }

    // ── Refused for a stranger ──────────────────────────────────

    public function test_a_coach_cannot_list_another_teams_groups(): void
    {
        Sanctum::actingAs($this->owner);

        $this->getJson("/api/teams/{$this->strangerTeam}/groups")->assertStatus(403);
    }

    public function test_a_coach_cannot_read_another_teams_players(): void
    {
        Sanctum::actingAs($this->owner);

        $this->getJson("/api/teams/{$this->strangerTeam}/players")->assertStatus(403);
    }

    public function test_a_coach_cannot_create_a_group_on_another_team(): void
    {
        Sanctum::actingAs($this->owner);

        $this->postJson("/api/teams/{$this->strangerTeam}/groups", $this->payload())->assertStatus(403);
    }

    public function test_a_coach_cannot_rename_another_coachs_group(): void
    {
        $group = $this->groupOn($this->strangerTeam);
        Sanctum::actingAs($this->owner);

        $this->putJson("/api/groups/{$group->id}", $this->payload())->assertStatus(403);
        $this->assertSame('Their Unit', $group->fresh()->group_name, 'A refused rename must change nothing.');
    }

    public function test_a_coach_cannot_delete_another_coachs_group(): void
    {
        $group = $this->groupOn($this->strangerTeam);
        Sanctum::actingAs($this->owner);

        $this->deleteJson("/api/groups/{$group->id}")->assertStatus(403);
        $this->assertNotNull($group->fresh(), 'A refused delete must leave the group in place.');
    }

    // ── Still works for the owner ───────────────────────────────

    public function test_the_owner_can_still_list_create_rename_and_delete(): void
    {
        Sanctum::actingAs($this->owner);

        $this->getJson("/api/teams/{$this->ownTeam}/groups")->assertStatus(200);
        $this->postJson("/api/teams/{$this->ownTeam}/groups", $this->payload())->assertStatus(200);

        $group = TeamGroup::where('team_id', $this->ownTeam)->firstOrFail();
        $this->putJson("/api/groups/{$group->id}", $this->payload() + ['status' => 'inactive'])->assertStatus(200);
        $this->deleteJson("/api/groups/{$group->id}")->assertStatus(200);
    }

    public function test_an_assistant_coach_inherits_their_head_coachs_teams(): void
    {
        $assistant = User::factory()->create([
            'role' => 'qb', 'status' => 'approved', 'head_coach_id' => $this->owner->id,
        ]);
        $assistant->givePermissionTo(
            \Spatie\Permission\Models\Permission::findOrCreate('team_group.view', 'web')
        );

        Sanctum::actingAs($assistant);

        $this->getJson("/api/teams/{$this->ownTeam}/groups")->assertStatus(200);
        $this->getJson("/api/teams/{$this->strangerTeam}/groups")->assertStatus(403);
    }
}
