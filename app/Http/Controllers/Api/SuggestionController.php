<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\MapsHmarkPlayImage;
use App\Http\Controllers\Controller;
use App\Models\DefensivePlay;
use App\Models\Play;
use App\Services\PlayRppScoreCalculator;
use App\Support\ConfiguredPlaySort;
use App\Support\LeagueOwnership;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class SuggestionController extends Controller
{
    use MapsHmarkPlayImage;

    public function __construct(
        private readonly PlayRppScoreCalculator $rppCalculator,
        private readonly ConfiguredPlaySort $playSort,
    ) {
    }

    public function getSuggestedPlays($league, Request $request)
    {
        $request->validate([
            'h_mark_position' => $this->hMarkPositionValidationRule(),
            'distance' => 'nullable|integer|min:1|max:100',
            'sort' => 'nullable|string|max:500',
        ]);

        // The {league} segment carried no weight: every query below scoped on
        // the league_id in the request body instead, and nothing checked who
        // owned it. A head coach could read another coach's suggested plays by
        // naming their league. The permission middleware does not help here -
        // head_coach holds Spatie's '*' wildcard, so it passes for everyone.
        //
        // Same guard the league update endpoint already uses, which resolves
        // assistant coaches and QBs through their head coach.
        $leagueModel = LeagueOwnership::leagueForHeadCoach((int) $league);
        LeagueOwnership::assertLeagueOwnedByHeadCoach($leagueModel);

        // Pin the body parameter to the league we just authorised, so the two
        // can never drift apart again. The app already sends the same value in
        // both places.
        $request->merge(['league_id' => (int) $league]);

        $possession = $request->input('possession');
        Log::info(['possession' => $possession]);

        $sorts = $this->playSort->parseSort($request->input('sort'));

        if ($possession === 'defensive') {
            Log::info(['possession defensive' => $possession]);

            return $this->getDefensivePlays($request, $sorts);
        }

        Log::info(['possession offensive' => $possession]);

        return $this->getOffensivePlays($request, $sorts);
    }

    protected function getOffensivePlays(Request $request, array $sorts = [])
    {
        $leagueId = $request->league_id;
        $matchId = $request->match_id;
        $isPractice = filter_var($request->is_practice, FILTER_VALIDATE_BOOLEAN);

        // When RPP is off - globally by the Super Admin flag, or for this
        // league - suggestions must not quietly rank by an RPP score. Empty
        // bench collections make every matchup score 0 and leave ordering to
        // the other sort criteria, which is what "without RPP" means here.
        $rppActive = \App\Services\RppFeature::activeForLeagueId($leagueId);

        [$offenseByPosition, $defenseByPosition] = $rppActive
            ? $this->rppCalculator->buildBenchPlayersByPosition((int) $matchId, $isPractice)
            : [collect(), collect()];

        $query = Play::with(['roles', 'playResults', 'offensiveTargets.offensivePosition', 'offensiveTargets.defensivePosition'])
            ->whereHas('configuredLeagues', function ($q) use ($leagueId, $matchId) {
                $q->where('configure_plays.league_id', $leagueId)
                    ->where('configure_plays.match_id', $matchId);
            });

        $filters = [
            'preferred_down' => $request->input('down'),
            'possession' => $request->input('possession'),
            'strategies' => $request->input('strategy'),
            'min_expected_yard' => $request->input('expectedyard'),
        ];

        foreach ($filters as $field => $value) {
            if (!in_array($value, [null, '', 'null'], true)) {
                if ($field == 'preferred_down' || $field == 'strategies') {
                    $query->whereRaw("FIND_IN_SET(?, $field)", [$value]);
                } elseif ($field === 'min_expected_yard') {
                    // Selecting "Open Down" itself means "no yardage restriction" -
                    // every play matches. Otherwise, a play tagged "open_down" is
                    // usable under any yardage gain, so it always matches too.
                    if ($value !== 'open_down') {
                        $query->where(function ($q) use ($value) {
                            $q->where('min_expected_yard', $value)->orWhere('min_expected_yard', 'open_down');
                        });
                    }
                } else {
                    $query->where($field, $value);
                }
            }
        }

        // play_results carries no league/team column of its own - it's only
        // reachable to a league via its game_id - so every count below must join
        // through games and filter to the requesting league, or a Global Play's
        // stats bleed in from every other league that has ever used it.
        $scoped = function ($q) use ($leagueId) {
            $q->join('games', 'games.id', '=', 'play_results.game_id')
                ->where('games.league_id', $leagueId);
        };

        $plays = $query->withCount([
            'playResults as win_result' => function ($q) use ($scoped) {
                $scoped($q);
                $q->where('play_results.result', 'win')->where('play_results.is_practice', 0);
            },
            'playResults as win_result_rain' => function ($q) use ($scoped) {
                $scoped($q);
                $q->where('play_results.result', 'win')->where('play_results.weather', 'rain');
            },
            'playResults as win_result_snow' => function ($q) use ($scoped) {
                $scoped($q);
                $q->where('play_results.result', 'win')->where('play_results.weather', 'snow');
            },
            'playResults as loss_result' => function ($q) use ($scoped) {
                $scoped($q);
                $q->where('play_results.result', 'loss')->where('play_results.is_practice', 0);
            },
            'playResults as practice_win_result' => function ($q) use ($scoped) {
                $scoped($q);
                $q->where('play_results.result', 'win')->where('play_results.is_practice', 1);
            },
            'playResults as practice_loss_result' => function ($q) use ($scoped) {
                $scoped($q);
                $q->where('play_results.result', 'loss')->where('play_results.is_practice', 1);
            },
            'playResults as total_count' => function ($q) use ($scoped) {
                $scoped($q);
                $q->where('play_results.is_practice', 0);
            },
            'playResults as total_practice_count' => function ($q) use ($scoped) {
                $scoped($q);
                $q->where('play_results.is_practice', 1);
            },
            'playResults as total_rain' => function ($q) use ($scoped) {
                $scoped($q);
                $q->where('play_results.weather', 'rain');
            },
            'playResults as total_snow' => function ($q) use ($scoped) {
                $scoped($q);
                $q->where('play_results.weather', 'snow');
            },
        ])->withAvg(['playResults as yardage_difference' => $scoped], 'yardage_difference')->get();

        $plays = $plays->map(function ($play) use ($offenseByPosition, $defenseByPosition) {
            return $this->rppCalculator->enrichPlayWithRppScore($play, $offenseByPosition, $defenseByPosition);
        });

        $plays = $this->playSort->applyCollectionSorts($plays, $sorts);

        $winField = $isPractice ? 'practice_win_result' : 'win_result';

        $topByScore = $plays->where('total_score', '>', 0)->sortByDesc('total_score')
            ->take(3)
            ->values();

        $winningPlays = $plays->where($winField, '>', 0)->sortByDesc($winField);
        $nonWinningPlays = $plays->where($winField, '<=', 0)->sortByDesc($winField);
        $topByWins = $winningPlays->take(3);

        if ($topByWins->count() < 3) {
            $needed = 3 - $topByWins->count();
            $topByWins = $topByWins->concat($nonWinningPlays->take($needed));
        }

        $topByWins = $topByWins->values();
        $hMarkPosition = $this->resolveHMarkPosition($request);

        return response()->json([
            'top_by_score' => $topByScore
                ->map(fn (Play $play) => $this->mapOffensivePlayImage($play, $hMarkPosition))
                ->values(),
            'top_by_success' => $topByWins
                ->map(fn (Play $play) => $this->mapOffensivePlayImage($play, $hMarkPosition))
                ->values(),
        ]);
    }

    public function getDefensivePlays(Request $request, array $sorts = [])
    {
        $leagueId = $request->input('league_id');

        $playerIds = \DB::table('opponent_package_player')
            ->where('opponent_team_package_id', $request->input('pkg'))
            ->pluck('player_id')
            ->toArray();

        $hasMatchingPlayers = false;

        if (!empty($playerIds)) {
            $matchingCount = DefensivePlay::whereHas('personals', function ($query) use ($playerIds) {
                $query->whereIn('teamplayer_id', $playerIds);
            })
                ->where('league_id', $leagueId)
                ->count();

            if ($matchingCount > 0) {
                $hasMatchingPlayers = true;
            }
        }

        $query = DefensivePlay::with([
            'playResults',
            'strategyBlitz',
            'formation',
            'personals.teamPlayer.player',
            'personals',
        ])->where('league_id', $leagueId);

        if ($hasMatchingPlayers) {
            $query->whereHas('personals', function ($subQuery) use ($playerIds) {
                $subQuery->whereIn('teamplayer_id', $playerIds);
            });
        } else {
            $filters = [
                'preferred_down' => $request->input('down'),
                'strategies' => $request->input('strategy'),
                'min_expected_yard' => $request->input('expectedyard'),
            ];

            foreach ($filters as $field => $value) {
                if (!in_array($value, [null, '', 'null'], true)) {
                    switch ($field) {
                        case 'preferred_down':
                        case 'strategies':
                            $query->whereRaw("FIND_IN_SET(?, $field)", [$value]);
                            break;
                        case 'min_expected_yard':
                            // Selecting "Open Down" itself means "no yardage
                            // restriction" - every play matches. Otherwise, a play
                            // tagged "open_down" always matches any other value too.
                            if ($value !== 'open_down') {
                                $query->where(function ($q) use ($value) {
                                    $q->where('min_expected_yard', $value)->orWhere('min_expected_yard', 'open_down');
                                });
                            }
                            break;
                        default:
                            $query->where($field, $value);
                            break;
                    }
                }
            }
        }

        // play_results carries no league/team column of its own - it's only
        // reachable to a league via its game_id - so every count below must join
        // through games and filter to the requesting league, or a Global Play's
        // stats bleed in from every other league that has ever used it.
        $scopedDefensive = function ($q) use ($leagueId) {
            $q->join('games', 'games.id', '=', 'play_results.game_id')
                ->where('games.league_id', $leagueId);
        };

        $defensivePlays = $query->withCount([
            'playResults as win_result' => function ($q) use ($scopedDefensive) {
                $scopedDefensive($q);
                $q->where('play_results.result', 'win')->where('play_results.is_practice', 0);
            },
            'playResults as practice_win_result' => function ($q) use ($scopedDefensive) {
                $scopedDefensive($q);
                $q->where('play_results.result', 'win')->where('play_results.is_practice', 1);
            },
            'playResults as win_result_rain' => function ($q) use ($scopedDefensive) {
                $scopedDefensive($q);
                $q->where('play_results.result', 'win')->where('play_results.weather', 'rain');
            },
            'playResults as win_result_snow' => function ($q) use ($scopedDefensive) {
                $scopedDefensive($q);
                $q->where('play_results.result', 'win')->where('play_results.weather', 'snow');
            },
            'playResults as total_rain' => function ($q) use ($scopedDefensive) {
                $scopedDefensive($q);
                $q->where('play_results.weather', 'rain');
            },
            'playResults as total_snow' => function ($q) use ($scopedDefensive) {
                $scopedDefensive($q);
                $q->where('play_results.weather', 'snow');
            },
            'playResults as loss_result' => function ($q) use ($scopedDefensive) {
                $scopedDefensive($q);
                $q->where('play_results.result', 'loss');
            },
            'playResults as total_count' => function ($q) use ($scopedDefensive) {
                $scopedDefensive($q);
                $q->where('play_results.is_practice', 0);
            },
            'playResults as total_practice_count' => function ($q) use ($scopedDefensive) {
                $scopedDefensive($q);
                $q->where('play_results.is_practice', 1);
            },
        ])
            ->withAvg(['playResults as yardage_difference' => $scopedDefensive], 'yardage_difference')
            ->get();

        $defensivePlays = $this->playSort->applyCollectionSorts($defensivePlays, $sorts);

        return response()->json($defensivePlays);
    }
}
