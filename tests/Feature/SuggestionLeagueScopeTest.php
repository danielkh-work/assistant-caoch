<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Suggested plays must belong to a league the caller actually owns.
 *
 * The {league} segment in the route carried no weight: every query scoped on
 * the league_id sent in the request body, and nothing checked ownership. A
 * head coach could read another coach's suggested plays simply by naming
 * their league id. The permission middleware is no defence here - head_coach
 * holds Spatie's '*' wildcard, so permission checks pass for every coach.
 */
class SuggestionLeagueScopeTest extends TestCase
{
    use DatabaseTransactions;

    private User $mine;

    private int $myLeague;

    private int $theirLeague;

    protected function setUp(): void
    {
        parent::setUp();

        $sportId = DB::table('sports')->insertGetId(['title' => 'Scope Sport']);
        $ruleId = DB::table('league_rules')->value('id') ?? 1;

        $this->mine = User::factory()->create(['role' => 'head_coach', 'status' => 'approved']);
        $other = User::factory()->create(['role' => 'head_coach', 'status' => 'approved']);

        $this->myLeague = DB::table('leagues')->insertGetId([
            'sport_id' => $sportId, 'league_rule_id' => $ruleId,
            'title' => 'My League', 'number_of_team' => 2, 'user_id' => $this->mine->id,
        ]);
        $this->theirLeague = DB::table('leagues')->insertGetId([
            'sport_id' => $sportId, 'league_rule_id' => $ruleId,
            'title' => 'Their League', 'number_of_team' => 2, 'user_id' => $other->id,
        ]);
    }

    private function ask(int $leagueInPath, ?int $leagueInBody = null)
    {
        $query = http_build_query([
            'league_id' => $leagueInBody ?? $leagueInPath,
            'match_id' => 1,
            'possession' => 'offensive',
        ]);

        return $this->getJson("/api/leagues/{$leagueInPath}/get-suggested-plays?{$query}");
    }

    public function test_a_coach_can_read_suggestions_for_their_own_league(): void
    {
        Sanctum::actingAs($this->mine);

        $this->ask($this->myLeague)->assertStatus(200);
    }

    public function test_a_coach_cannot_read_suggestions_for_another_coachs_league(): void
    {
        Sanctum::actingAs($this->mine);

        $this->ask($this->theirLeague)->assertStatus(403);
    }

    public function test_a_spoofed_body_league_id_cannot_widen_the_scope(): void
    {
        Sanctum::actingAs($this->mine);

        // Authorised league in the path, somebody else's in the body. The body
        // value is pinned to the authorised one rather than honoured.
        $this->ask($this->myLeague, $this->theirLeague)->assertStatus(200);
    }

    public function test_an_assistant_coach_inherits_their_head_coachs_access(): void
    {
        $assistant = User::factory()->create([
            'role' => 'qb',
            'status' => 'approved',
            'head_coach_id' => $this->mine->id,
        ]);

        // A bare factory 'qb' holds no permissions at all, so the
        // permission middleware would refuse before this guard is reached and
        // the test would pass for the wrong reason. Grant just the one the
        // route requires, so what is under test here is the league scope.
        $permission = \Spatie\Permission\Models\Permission::findOrCreate(
            'matchstart.system_suggestion.use',
            'web'
        );
        $assistant->givePermissionTo($permission);

        Sanctum::actingAs($assistant);

        $this->ask($this->myLeague)->assertStatus(200);
        $this->ask($this->theirLeague)->assertStatus(403);
    }

    public function test_a_refusal_is_a_403_and_not_a_500(): void
    {
        // abort(403) raises a Symfony HttpException, which the API exception
        // handler did not recognise and reported as a 500 "Internal Server
        // Error" - for this guard and for every other abort() in the app.
        Sanctum::actingAs($this->mine);

        $response = $this->ask($this->theirLeague);

        $response->assertStatus(403);
        $this->assertSame(403, $response->json('status'));
    }
}
