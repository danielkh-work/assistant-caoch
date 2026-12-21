<?php

namespace App\Services;

use App\Models\TeamGroup;
use Illuminate\Support\Facades\DB;

/**
 * Group-level RPP: a rating for a personnel group rather than a single player.
 *
 * CANDIDATE, NOT LIVE. Nothing in the match-scoring path calls this. The
 * aggregation rule below (mean of the rated members) is the proposal put to
 * the product owner; it is implemented and tested so the numbers can be looked
 * at before anyone commits to it, not because it has been approved.
 *
 * Why the mean, and not the sum: the sum punishes a group for a player nobody
 * has rated yet - an 11-man group with one unrated member scores lower than a
 * 10-man group that is fully rated, which reads as "weaker" when it actually
 * means "less is known". The mean is unaffected by that, at the cost of
 * ignoring roster size. Both are reported here so the caller can use either.
 *
 * Ratings sit on a 0-10 scale. Every populated rating in the database falls in
 * that range; nothing is normalised or rescaled here.
 */
class GroupRppCalculator
{
    public const METHOD_AVERAGE = 'average';

    public const SCALE_MIN = 0;

    public const SCALE_MAX = 10;

    /**
     * Rate one group.
     *
     * @return array<string,mixed>
     */
    public function forGroup(TeamGroup $group): array
    {
        [$memberIds, $table] = $this->rosterOf($group);

        $assigned = count($memberIds);

        if ($assigned === 0) {
            return $this->result($group, $table, [], [], 0);
        }

        // Scoped to the group's own team. Group rosters are a JSON list of row
        // ids, and an id from another team would otherwise resolve happily and
        // quietly fold a stranger's rating into this group's average.
        $rows = DB::table($table)
            ->whereIn('id', $memberIds)
            ->where('team_id', $group->team_id)
            ->whereNull('deleted_at')
            ->get(['id', 'rpp', 'ofp']);

        $ratings = [];
        $unrated = [];

        foreach ($memberIds as $id) {
            $row = $rows->firstWhere('id', $id);
            $value = $row ? self::resolveRating($row->rpp ?? null, $row->ofp ?? null) : null;

            if ($value === null) {
                $unrated[] = (int) $id;
            } else {
                $ratings[(int) $id] = $value;
            }
        }

        return $this->result($group, $table, $ratings, $unrated, $assigned);
    }

    /**
     * The authoritative rating for one player, as a float, or null when no
     * rating has ever been recorded.
     *
     * `rpp` is the current column; `ofp` is the legacy one that the January
     * 2026 migration left behind without a backfill, and which the frontend
     * still uses as the name of the field it posts. Reading `ofp` as a
     * fallback makes those rows usable without rewriting a single stored
     * value.
     *
     * A stored 0 is a real rating - a player the coach judged as a zero - and
     * is kept distinct from "nobody has rated this player", which is null.
     */
    public static function resolveRating($rpp, $ofp): ?float
    {
        $own = self::toRating($rpp);

        if ($own !== null && $own !== 0.0) {
            return $own;
        }

        $legacy = self::toRating($ofp);

        if ($legacy !== null && $legacy !== 0.0) {
            return $legacy;
        }

        if ($own !== null || $legacy !== null) {
            return 0.0;
        }

        return null;
    }

    private static function toRating($value): ?float
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        if ($trimmed === '' || ! is_numeric($trimmed)) {
            return null;
        }

        return (float) $trimmed;
    }

    /**
     * The roster: the member ids, and the table their ids point at.
     *
     * A group carries either `players` or `practice_players`, never both.
     *
     * @return array{0:array<int,int>,1:string}
     */
    private function rosterOf(TeamGroup $group): array
    {
        $practice = $this->idsFrom($group->practice_players);

        if ($practice !== []) {
            return [$practice, 'practice_team_players'];
        }

        return [$this->idsFrom($group->players), 'team_players'];
    }

    /** @return array<int,int> */
    private function idsFrom($raw): array
    {
        $list = is_array($raw) ? $raw : json_decode((string) $raw, true);

        if (! is_array($list)) {
            return [];
        }

        $ids = [];

        foreach ($list as $entry) {
            if (is_array($entry) && isset($entry['id'])) {
                $ids[] = (int) $entry['id'];
            } elseif (is_numeric($entry)) {
                $ids[] = (int) $entry;
            }
        }

        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * @param  array<int,float>  $ratings
     * @param  array<int,int>  $unrated
     * @return array<string,mixed>
     */
    private function result(TeamGroup $group, string $table, array $ratings, array $unrated, int $assigned): array
    {
        $rated = count($ratings);
        $sufficient = $rated > 0;

        return [
            'group_id' => (int) $group->id,
            'team_id' => (int) $group->team_id,
            'group_name' => $group->group_name,
            'type' => $group->type,
            'group_level' => (int) $group->group_level,
            'roster_source' => $table,
            'method' => self::METHOD_AVERAGE,
            'scale' => ['min' => self::SCALE_MIN, 'max' => self::SCALE_MAX],

            'assigned_players' => $assigned,
            'rated_players' => $rated,
            'unrated_players' => $assigned - $rated,
            'unrated_player_ids' => $unrated,
            // 0.0 when nothing is assigned, so callers never divide by zero.
            'rating_coverage' => $assigned > 0 ? round($rated / $assigned, 4) : 0.0,
            'fully_rated' => $assigned > 0 && $rated === $assigned,

            // Null, never 0, when there is nothing to average. A zero here
            // would be indistinguishable from a group of genuinely zero-rated
            // players, which is the confusion this whole exercise is about.
            'average_rpp' => $sufficient ? round(array_sum($ratings) / $rated, 2) : null,
            'total_rpp' => $sufficient ? round(array_sum($ratings), 2) : null,

            'has_sufficient_data' => $sufficient,
            'insufficient_reason' => $sufficient
                ? null
                : ($assigned === 0 ? 'no_players_assigned' : 'no_rated_players'),
        ];
    }
}
