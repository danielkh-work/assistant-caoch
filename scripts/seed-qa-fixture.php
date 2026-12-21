<?php
/**
 * QA fixture seeder for the RPP / group-management browser tests.
 *
 * Run:  php scripts/seed-qa-fixture.php
 *
 * Identifies the QA coach by the QA_COACH_EMAIL environment variable, the same
 * one the Playwright scripts use. No credentials are stored in this file.
 *
 * SAFETY CONTRACT — read before changing anything here:
 *   - ADDITIVE ONLY. It INSERTs. It never UPDATEs or DELETEs a row it did not
 *     create in this same run.
 *   - IDEMPOTENT. Running it twice creates nothing the second time and prints
 *     the same ids.
 *   - TRANSACTIONAL. Any failure rolls the whole thing back.
 *   - It creates its own leagues. It never attaches fixture data to a league it
 *     did not make, so it cannot touch customer records.
 *
 * It deliberately creates practice players WITHOUT practice_team_player_positions
 * rows. That is the exact condition that produced the empty position dropdown in
 * the Practice Mode assignment modal, and practice-qa.mjs asserts against it.
 *
 * Builds two complete setups:
 *   "RPP QA Practice 11p"  — 11-a-side
 *   "RPP QA Practice 12p"  — 12-a-side
 * each with an offense team, a defense team, practice players, regular team
 * players (the group screen reads those), a practice game, and the
 * configured_playing_team_players rows the assignment modal needs.
 */

require __DIR__.'/../vendor/autoload.php';
$app = require_once __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

// ---------------------------------------------------------------------------
// Production guard. This writes rows, so it must never run against a customer
// database, however it was invoked. Refusing on APP_ENV alone is not enough:
// a mis-set .env would defeat it. A second, explicit opt-in is required for
// anything that is not a local or testing environment.
// ---------------------------------------------------------------------------
$env = app()->environment();
$database = config('database.connections.'.config('database.default').'.database');
$host = config('database.connections.'.config('database.default').'.host');

if (app()->environment('production')) {
    fwrite(STDERR, "REFUSED: APP_ENV is production. This script writes rows and will not run here.\n");
    exit(3);
}

if (! app()->environment(['local', 'testing'])) {
    if (getenv('QA_SEED_I_UNDERSTAND') !== 'yes') {
        fwrite(STDERR, "REFUSED: APP_ENV is '{$env}', which is neither local nor testing.\n");
        fwrite(STDERR, "Target database: {$database} on {$host}\n");
        fwrite(STDERR, "If that really is a disposable QA database, re-run with:\n");
        fwrite(STDERR, "  QA_SEED_I_UNDERSTAND=yes php scripts/seed-qa-fixture.php\n");
        exit(3);
    }
}

fwrite(STDERR, "Seeding into '{$database}' on {$host} (APP_ENV={$env}).\n");

$email = getenv('QA_COACH_EMAIL') ?: '';
if ($email === '') {
    fwrite(STDERR, "Set QA_COACH_EMAIL to the head-coach account that should own the fixture.\n");
    fwrite(STDERR, "See qa/rpp/README.md in the frontend repository.\n");
    exit(2);
}

$coach = DB::table('users')->where('email', $email)->first();
if (! $coach) {
    fwrite(STDERR, "No user found for QA_COACH_EMAIL. Create the account first.\n");
    exit(2);
}
$COACH = (int) $coach->id;

if ((int) ($coach->is_subscribe ?? 0) !== 1) {
    fwrite(STDERR, "WARNING: that account has is_subscribe != 1. A router guard will\n");
    fwrite(STDERR, "redirect it to /sports and every browser assertion will fail.\n");
}

$out = [];
DB::beginTransaction();
try {

    $ruleId = DB::table('league_rules')->value('id') ?? 1;

    $mkLeague = function (int $players) use ($COACH, $ruleId) {
        $title = "RPP QA Practice {$players}p";
        $existing = DB::table('leagues')->where('user_id', $COACH)->where('title', $title)->first();
        if ($existing) { return (int) $existing->id; }
        return DB::table('leagues')->insertGetId([
            'sport_id'                => 1,
            'league_rule_id'          => $ruleId,
            'number_of_team'          => 2,
            'title'                   => $title,
            'user_id'                 => $COACH,
            'number_of_players'       => $players,
            'practice_number_players' => $players,
            'created_at'              => now(),
            'updated_at'              => now(),
        ]);
    };

    $mkTeam = function (int $leagueId, string $name) {
        $existing = DB::table('league_teams')
            ->where('league_id', $leagueId)->where('team_name', $name)->first();
        if ($existing) { return (int) $existing->id; }
        return DB::table('league_teams')->insertGetId([
            'league_id'   => $leagueId,
            'team_name'   => $name,
            'type'        => 1,
            'is_practice' => 1,
            'sport_id'    => 1,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);
    };

    // Practice players. No practice_team_player_positions rows on purpose.
    $mkPracticePlayers = function (int $teamId, int $leagueId, int $n, string $side, string $prefix) {
        $have = DB::table('practice_team_players')
            ->where('team_id', $teamId)->whereNull('deleted_at')->pluck('id')->all();
        if (count($have) >= $n) { return $have; }
        $ids = $have;
        for ($i = count($have) + 1; $i <= $n; $i++) {
            $pid = DB::table('players')->insertGetId([
                'name' => "$prefix $i", 'speed' => 2,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $ids[] = DB::table('practice_team_players')->insertGetId([
                'team_id'    => $teamId,
                'player_id'  => $pid,
                'league_id'  => $leagueId,
                'name'       => "$prefix $i",
                'number'     => (string) (10 + $i),
                'position'   => $side,
                'type'       => $side,
                'speed'      => 2,
                'weight'     => 180,
                'height'     => 70,
                'dob'        => '2007-01-01',
                'rpp'        => (string) (3 + ($i % 7)),   // 0-10 scale
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        return $ids;
    };

    // Regular roster players: the group-management screen reads team_players.
    $mkTeamPlayers = function (int $teamId, int $leagueId, int $n, string $prefix) {
        $have = DB::table('team_players')
            ->where('team_id', $teamId)->whereNull('deleted_at')->count();
        if ($have >= $n) { return $have; }
        for ($i = $have + 1; $i <= $n; $i++) {
            $pid = DB::table('players')->insertGetId([
                'name' => "$prefix Player $i", 'speed' => 2,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('team_players')->insert([
                'team_id'    => $teamId,
                'player_id'  => $pid,
                'league_id'  => $leagueId,
                'name'       => "$prefix Player $i",
                'number'     => (string) (20 + $i),
                'position'   => 'offence',
                'type'       => 'offence',
                'size'       => 0,
                'strength'   => 0,
                'speed'      => 2,
                'weight'     => 180,
                'height'     => 70,
                'dob'        => '2007-01-01',
                'rpp'        => (string) (2 + ($i % 8)),   // 0-10 scale
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        return $n;
    };

    // Makes practice players selectable in the "Assign Offense" modal.
    $mkConfigured = function (int $gameId, int $myTeam, int $oppTeam) {
        $n = 0;
        $sides = [
            ['team' => $myTeam,  'teamType' => 1, 'type' => 'offensive'],
            ['team' => $oppTeam, 'teamType' => 2, 'type' => 'defensive'],
        ];
        foreach ($sides as $side) {
            $players = DB::table('practice_team_players')
                ->where('team_id', $side['team'])->whereNull('deleted_at')->pluck('id');
            foreach ($players as $pid) {
                $exists = DB::table('configured_playing_team_players')
                    ->where('match_id', $gameId)
                    ->where('practice_player_id', $pid)
                    ->whereNull('deleted_at')->exists();
                if ($exists) { continue; }
                DB::table('configured_playing_team_players')->insert([
                    'game_type'          => 2,
                    'match_id'           => $gameId,
                    'team_id'            => $side['team'],
                    'player_id'          => null,
                    'practice_player_id' => $pid,
                    'type'               => $side['type'],
                    'team_type'          => $side['teamType'],
                    'created_at'         => now(),
                    'updated_at'         => now(),
                ]);
                $n++;
            }
        }
        return $n;
    };

    foreach ([11, 12] as $n) {
        $leagueId = $mkLeague($n);
        $off = $mkTeam($leagueId, "QA {$n}p Offense");
        $def = $mkTeam($leagueId, "QA {$n}p Defense");

        $mkPracticePlayers($off, $leagueId, $n, 'offence',  "Off{$n}");
        $mkPracticePlayers($def, $leagueId, $n, 'deffence', "Def{$n}");   // sic: two f's, as in the schema
        $mkTeamPlayers($off, $leagueId, $n + 3, "G{$n}");

        $game = DB::table('games')
            ->where('league_id', $leagueId)->where('type', 2)
            ->where('my_team_id', $off)->first();
        $gameId = $game ? (int) $game->id : DB::table('games')->insertGetId([
            'type'            => 2,
            'league_id'       => $leagueId,
            'creator_id'      => $COACH,
            'my_team_id'      => $off,
            'oponent_team_id' => $def,
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        $configured = $mkConfigured($gameId, $off, $def);

        $var = $n === 11 ? '11' : '12';
        $out[] = sprintf(
            "  %d-player:\n    QA_LEAGUE_%s=%d\n    QA_TEAM_%s=%d   (defense team %d)\n    QA_GAME_%s=%d\n    +%d configured playing players",
            $n, $var, $leagueId, $var, $off, $def, $var, $gameId, $configured
        );
    }

    DB::commit();
    echo "QA fixture ready (additive only, nothing existing was modified):\n";
    echo implode("\n", $out)."\n\n";
    echo "Export the ids above if they differ from the defaults in qa/rpp/README.md.\n";
} catch (\Throwable $e) {
    DB::rollBack();
    fwrite(STDERR, "ROLLED BACK, nothing was written: ".$e->getMessage()."\n");
    exit(1);
}
