<?php

namespace App\Services;

/**
 * Candidate replacement for the matchup term in PlayRppScoreCalculator.
 *
 * NOT WIRED INTO SCORING. Nothing in the request path calls this. It exists so
 * the proposed numbers can be compared against the live ones before anyone
 * decides to switch, and so the switch can be costed honestly.
 *
 * The live formula is diff * (diff / defRpp), i.e. diff² / defRpp. Squaring
 * throws the sign away, so on the real 0-10 scale a group that is beaten 3-v-9
 * scores 4 while a group genuinely ahead 6-v-5 scores 0.2: the engine ranks
 * the losing matchup twenty times higher. The candidate is the plain signed
 * difference of the two side averages:
 *
 *     advantage = offensiveAverageRpp - defensiveAverageRpp
 *
 *     8 v 6 -> +2   (advantage)
 *     6 v 8 -> -2   (disadvantage)
 *     7 v 7 ->  0   (balanced)
 *     either side unrated -> null (insufficient data, NOT zero)
 *
 * KNOWN CONSUMER INCOMPATIBILITIES - these must be fixed in the same change
 * as any switch, or negative matchups will silently vanish:
 *
 *   1. SuggestionController::suggestions filters `total_score > 0` before
 *      ranking. Every disadvantaged play would be dropped from suggestions
 *      entirely rather than ranked last.
 *   2. PlaySuggestion.vue applies the same `> 0` filter client-side.
 *   3. PlaySuggestion.vue treats `total_score === 0` as "no RPP data". Under
 *      the candidate, 0 is a real result - an evenly matched play - and is
 *      distinct from null/insufficient.
 *   4. Range changes from [0, inf) in practice to [-10, +10]. Anything that
 *      assumes a non-negative score, including display formatting, needs
 *      revisiting. Sorting stays descending; that part is unaffected.
 */
class MatchupAdvantageCandidate
{
    public const MIN = -10.0;

    public const MAX = 10.0;

    /**
     * The signed advantage, or null when either side has no rating at all.
     *
     * A side average of 0.0 is a real rating and is scored; "nobody has rated
     * this side" is null and is not.
     */
    public function advantage(?float $offensiveAverage, ?float $defensiveAverage): ?float
    {
        if ($offensiveAverage === null || $defensiveAverage === null) {
            return null;
        }

        return round($offensiveAverage - $defensiveAverage, 2);
    }

    /**
     * The advantage plus the context a caller needs to render or rank it.
     *
     * @return array<string,mixed>
     */
    public function evaluate(?float $offensiveAverage, ?float $defensiveAverage): array
    {
        $advantage = $this->advantage($offensiveAverage, $defensiveAverage);
        $sufficient = $advantage !== null;

        return [
            'offensive_average_rpp' => $offensiveAverage,
            'defensive_average_rpp' => $defensiveAverage,
            'advantage' => $advantage,
            'range' => ['min' => self::MIN, 'max' => self::MAX],
            'has_sufficient_data' => $sufficient,
            'insufficient_reason' => $sufficient ? null : $this->reason($offensiveAverage, $defensiveAverage),
            'verdict' => $sufficient ? $this->verdict($advantage) : 'insufficient_data',
        ];
    }

    private function reason(?float $off, ?float $def): string
    {
        if ($off === null && $def === null) {
            return 'neither_side_rated';
        }

        return $off === null ? 'offense_not_rated' : 'defense_not_rated';
    }

    private function verdict(float $advantage): string
    {
        if ($advantage > 0.0) {
            return 'advantage';
        }

        return $advantage < 0.0 ? 'disadvantage' : 'balanced';
    }
}
