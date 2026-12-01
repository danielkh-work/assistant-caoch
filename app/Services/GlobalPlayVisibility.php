<?php

namespace App\Services;

use App\Models\League;

/**
 * Which Global Plays a league is allowed to see and use.
 *
 * A play built for 12 players puts a twelfth man on the field that an
 * 11-player league has no position for - and the other way round - so a
 * Global Play only belongs in a league's playbook when the two agree on
 * how many players take the field.
 *
 * Every listing and every "attach this global play to my league" path goes
 * through here rather than spelling the rule out again, because a listing
 * that disagrees with the write path is exactly how a play nobody can see
 * still ends up in a playbook.
 */
class GlobalPlayVisibility
{
    /**
     * The number of players a league fields, or null when it never said.
     */
    public static function leaguePlayerCount(?int $leagueId): ?int
    {
        if (! $leagueId) {
            return null;
        }

        $count = League::whereKey($leagueId)->value('number_of_players');

        return $count ? (int) $count : null;
    }

    /**
     * Narrow a Global Play query to the plays this league can field.
     *
     * Untagged plays (player_count IS NULL) stay visible to everyone: every
     * play that existed before this feature is untagged, and filtering them
     * out would empty live playbooks overnight. They start filtering the
     * moment an admin tags them - that's the migration path, not an
     * oversight.
     *
     * A league with no player count of its own filters nothing, because
     * there is no count to match against.
     *
     * @param  \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder  $query
     */
    public static function applyPlayerCountFilter($query, ?int $playerCount)
    {
        if (! $playerCount) {
            return $query;
        }

        return $query->where(function ($q) use ($playerCount) {
            $q->whereNull('plays.player_count')
                ->orWhere('plays.player_count', $playerCount);
        });
    }

    /**
     * True when a play cannot be fielded by the given league.
     *
     * Mirrors applyPlayerCountFilter() exactly: an untagged play is never a
     * mismatch, and neither is anything at all for a league that never
     * stated a player count.
     */
    public static function isMismatched(?int $playPlayerCount, ?int $leaguePlayerCount): bool
    {
        if (! $playPlayerCount || ! $leaguePlayerCount) {
            return false;
        }

        return $playPlayerCount !== $leaguePlayerCount;
    }
}
