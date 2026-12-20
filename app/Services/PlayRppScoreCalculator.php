<?php

namespace App\Services;

use App\Models\BenchPlayer;
use App\Models\Game;
use App\Models\Play;
use Illuminate\Support\Collection;

class PlayRppScoreCalculator
{
    /**
     * @return array{0: Collection, 1: Collection} [offenseByPosition, defenseByPosition]
     */
    public function buildBenchPlayersByPosition(int $matchId, bool $isPractice = false): array
    {
        $gameData = Game::find($matchId);

        if ($gameData === null) {
            return [collect(), collect()];
        }

        $offenseByPosition = $this->fetchBenchBySide($matchId, $gameData, $isPractice, 'offence', 'myteam', $gameData->my_team_id);
        $defenseByPosition = $this->fetchBenchBySide($matchId, $gameData, $isPractice, 'deffence', 'opponent', $gameData->oponent_team_id);

        return [$offenseByPosition, $defenseByPosition];
    }

    public function calculateOffensiveTotalScore(
        Play $play,
        Collection $offenseByPosition,
        Collection $defenseByPosition
    ): float {
        $details = $this->buildOffensiveScoreDetails($play, $offenseByPosition, $defenseByPosition);

        return $details['total_score'];
    }

    /**
     * @return array{matchups: Collection, rpp_percentage_sum_by_offense: Collection, total_score: float}
     */
    public function buildOffensiveScoreDetails(
        Play $play,
        Collection $offenseByPosition,
        Collection $defenseByPosition
    ): array {
        $matchups = $play->offensiveTargets->map(function ($target) use ($offenseByPosition, $defenseByPosition) {
            $offPosName = $target->offensivePosition->name ?? null;
            $defPosName = $target->defensivePosition->name ?? null;
            $strength = $target->strength;

            if ($offPosName === null || $defPosName === null) {
                return [
                    'offensive_position' => $offPosName,
                    'strength' => $strength,
                    'defensive_position' => $defPosName,
                    'offensive_players' => collect(),
                    'defensive_players' => collect(),
                    'offensive_rpp' => 0,
                    'defensive_rpp' => 0,
                    'rpp_difference' => 0,
                    'strength_percentage' => ($strength ?? 100) / 100,
                    'rpp_difference_percentage' => 0,
                    'offensive_rpp_recorded' => false,
                    'defensive_rpp_recorded' => false,
                    'scored_without_rpp_data' => true,
                ];
            }

            $offPlayers = $offenseByPosition->get($offPosName, collect());
            $defPlayers = $defenseByPosition->get($defPosName, collect());

            $offRpp = $offPlayers->sum('rpp');
            $defRpp = $defPlayers->sum('rpp');
            $rppDifference = $offRpp - $defRpp;

            // "Nobody on this side has a rating" and "this side is rated 0"
            // both used to arrive here as 0 and score identically. They are
            // different facts and the caller has to be able to tell them apart.
            $offHasData = $offPlayers->isNotEmpty()
                && $offPlayers->contains(fn ($p) => ($p['rpp_recorded'] ?? false) === true);
            $defHasData = $defPlayers->isNotEmpty()
                && $defPlayers->contains(fn ($p) => ($p['rpp_recorded'] ?? false) === true);

            if ($defRpp > 0) {
                $ratio = $rppDifference / $defRpp;
            } else {
                // UNRESOLVED BUSINESS RULE. The original author left
                // "// or 1, depending on your game logic" here when this was
                // first written (21a3eee, 10 Feb 2026) and it was never
                // settled, so the behaviour is preserved rather than guessed
                // at. The surrounding flags now make the resulting 0 legible
                // instead of silent. See rpp_zero_denominator in the report.
                $ratio = 0;
            }

            $rppDifferencePercentage = $rppDifference * $ratio;
            $strengthPercentage = $strength / 100;

            return [
                'offensive_position' => $offPosName,
                'strength' => $strength,
                'defensive_position' => $defPosName,
                'offensive_players' => $offPlayers,
                'defensive_players' => $defPlayers,
                'offensive_rpp' => $offRpp,
                'defensive_rpp' => $defRpp,
                'rpp_difference' => $rppDifference,
                'strength_percentage' => $strengthPercentage,
                'rpp_difference_percentage' => $rppDifferencePercentage,
                'offensive_rpp_recorded' => $offHasData,
                'defensive_rpp_recorded' => $defHasData,
                // The score below is not a measurement of this matchup; it is
                // what the formula returns when it has nothing to measure.
                'scored_without_rpp_data' => ! $offHasData || ! $defHasData,
            ];
        });

        $sumRppPercentageByOffense = $matchups->groupBy('offensive_position')->map(function ($group) {
            $sum = $group->sum('rpp_difference_percentage');
            $strength = $group->first()['strength'] ?? 100;
            $strengthPercentage = $strength / 100;

            return $sum * $strengthPercentage;
        });

        // True when any matchup was scored with a side that has no ratings at
        // all. The number is still returned so nothing downstream breaks, but
        // a caller can now say "not enough data" instead of showing a 0 that
        // looks like a measured result.
        $scoredWithoutData = $matchups->contains(
            fn ($m) => ($m['scored_without_rpp_data'] ?? false) === true
        );

        return [
            'matchups' => $matchups,
            'rpp_percentage_sum_by_offense' => $sumRppPercentageByOffense,
            'total_score' => round((float) $sumRppPercentageByOffense->sum(), 2),
            'has_insufficient_rpp_data' => $scoredWithoutData,
        ];
    }

    public function enrichPlayWithRppScore(
        Play $play,
        Collection $offenseByPosition,
        Collection $defenseByPosition
    ): Play {
        $details = $this->buildOffensiveScoreDetails($play, $offenseByPosition, $defenseByPosition);
        $play->matchups = $details['matchups'];
        $play->rpp_percentage_sum_by_offense = $details['rpp_percentage_sum_by_offense'];
        $play->total_score = $details['total_score'];
        // Carried onto the play so the UI can tell "scored 0 because the sides
        // are evenly matched" apart from "scored 0 because nobody on one side
        // has a rating". Both used to arrive as a bare 0.
        $play->has_insufficient_rpp_data = $details['has_insufficient_rpp_data'];

        return $play;
    }

    private function fetchBenchBySide(
        int $matchId,
        Game $gameData,
        bool $isPractice,
        string $playerType,
        string $benchType,
        ?int $teamId
    ): Collection {
        return BenchPlayer::with(['player.player', 'practice_player'])
            ->where('game_id', $matchId)
            ->when(!$isPractice, function ($query) use ($teamId, $benchType) {
                $query->where('team_id', $teamId)
                    ->where('type', $benchType);
            })
            ->where('player_type', $playerType)
            ->get()
            ->filter(function ($benchPlayer) use ($isPractice) {
                if ($isPractice) {
                    return (bool) $benchPlayer->practice_player;
                }

                return $benchPlayer->player && $benchPlayer->player->player;
            })
            ->map(function ($benchPlayer) use ($isPractice) {
                $source = $isPractice ? $benchPlayer->practice_player : $benchPlayer->player;
                $basePlayer = $source->player ?? $source->practice_player ?? null;

                // Resolved the same way BenchPlayerController resolves it for
                // the screen. Reading the raw column here is what made the
                // engine score players as 0 while the coach was shown a real
                // rating inherited from the roster.
                $resolvedRpp = RppFeature::effectivePlayerRpp($benchPlayer);

                return [
                    'id' => $source->id ?? null,
                    'name' => $basePlayer->name ?? null,
                    'number' => $source->number ?? null,
                    'position_value' => $benchPlayer->position ?? null,
                    'rpp' => $resolvedRpp ?? 0,
                    // null means no rating recorded anywhere, which is not the
                    // same as a recorded 0 and must not be scored as one.
                    'rpp_recorded' => $resolvedRpp !== null,
                ];
            })
            ->groupBy('position_value');
    }
}
