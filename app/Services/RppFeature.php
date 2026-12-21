<?php

namespace App\Services;

use App\Models\BenchPlayer;
use App\Models\Game;
use App\Models\League;
use App\Models\SystemSetting;

/**
 * Single source of truth for "is RPP on, and for whom".
 *
 * Three separate things used to answer that question and disagreed with each
 * other: a hardcoded 'without_rpp' in the settings screens, a `?? 'with_rpp'`
 * fallback in Scoreboard/Suggestions, and a global RPP_CONFIGURATION key that
 * no scoring code ever read. A league with a NULL column therefore ran in RPP
 * mode in the engine while the UI told the coach RPP was unavailable.
 *
 * Precedence is fixed and one-directional: the Super Admin feature flag wins.
 * When it is off, no league is in RPP mode regardless of its own column, and
 * the column is left untouched so nothing is lost when the flag goes back on.
 */
class RppFeature
{
    /** Super Admin global kill switch. Absent means off. */
    public const SETTING_KEY = 'rpp_feature_enabled';

    public const MODE_WITH = 'with_rpp';

    public const MODE_WITHOUT = 'without_rpp';

    /**
     * What a league with no stored preference means.
     *
     * Deliberately 'without_rpp': the opposite default is what made 67 of 72
     * leagues silently score in RPP mode. A league opts in, it does not
     * opt out.
     */
    public const DEFAULT_MODE = self::MODE_WITHOUT;

    /** @return array<int, string> */
    public static function modes(): array
    {
        return [self::MODE_WITH, self::MODE_WITHOUT];
    }

    /** Is the feature available at all, globally? */
    public static function enabled(): bool
    {
        return SystemSetting::getBool(self::SETTING_KEY, false);
    }

    public static function setEnabled(bool $enabled, ?int $updatedBy): void
    {
        SystemSetting::setBool(self::SETTING_KEY, $enabled, $updatedBy);
    }

    /**
     * The league's own stored preference, normalised. Never consults the flag,
     * so the coach's saved choice survives the feature being switched off.
     */
    public static function storedModeFor(?League $league): string
    {
        $stored = $league?->rpp_configuration;

        return in_array($stored, self::modes(), true) ? $stored : self::DEFAULT_MODE;
    }

    /**
     * What the engine and every screen must actually act on.
     *
     * The global flag takes precedence over the league setting.
     */
    public static function effectiveModeFor(?League $league): string
    {
        if (! self::enabled()) {
            return self::MODE_WITHOUT;
        }

        return self::storedModeFor($league);
    }

    /** Should RPP scoring run for this league right now? */
    public static function activeFor(?League $league): bool
    {
        return self::effectiveModeFor($league) === self::MODE_WITH;
    }

    /** Same question where only the match is in hand. */
    public static function activeForMatch(?int $matchId): bool
    {
        if (! self::enabled()) {
            return false;
        }

        if ($matchId === null) {
            return false;
        }

        $leagueId = Game::whereKey($matchId)->value('league_id');

        return self::activeFor($leagueId === null ? null : League::find($leagueId));
    }

    /** Same question where only the league id is in hand. */
    public static function activeForLeagueId($leagueId): bool
    {
        if (! self::enabled()) {
            return false;
        }

        if ($leagueId === null || $leagueId === '') {
            return false;
        }

        return self::activeFor(League::find($leagueId));
    }

    /**
     * A bench player's RPP, resolving the same way the read API does.
     *
     * BenchPlayerController fell back to the roster player's rpp when the
     * bench row held 0, but the calculator read the raw column. The coach saw
     * a real number while the engine scored that player as nothing. Both now
     * call this.
     *
     * Resolution order: the bench row's own rating, then the roster player's
     * `rpp`, then the roster player's legacy `ofp`.
     *
     * The `ofp` step is not cosmetic. The January 2026 migration added `rpp`
     * and never backfilled it, so a rating entered before that date still sits
     * in `ofp` alone - 135 bench rows on this database carry no rating of
     * their own while their roster player is rated in `ofp`. Those players
     * scored as unrated purely because the engine was reading the newer of two
     * columns. Nothing is written back; the legacy value is read where it lies.
     *
     * Returns null for "no RPP recorded anywhere", which is not the same as a
     * recorded 0 and must not be scored as one. Note that these columns store
     * '' rather than NULL for an absent value, so emptiness is tested on the
     * text, not on null - the earlier null check never fired and every blank
     * bench row was being scored as a recorded zero.
     */
    public static function effectivePlayerRpp(?BenchPlayer $benchPlayer): ?int
    {
        if ($benchPlayer === null) {
            return null;
        }

        $player = $benchPlayer->player;

        $candidates = [
            $benchPlayer->rpp,
            self::attribute($player, 'rpp'),
            self::attribute($player, 'ofp'),
        ];

        $sawAValue = false;

        foreach ($candidates as $candidate) {
            $value = self::numericRating($candidate);

            if ($value === null) {
                continue;
            }

            $sawAValue = true;

            if ($value !== 0.0) {
                // Ratings are whole numbers in `rpp`; `ofp` holds a handful of
                // fractional ones. Rounding keeps the long-standing integer
                // contract this method's callers rely on.
                return (int) round($value);
            }
        }

        // Every recorded value was 0. A stored 0 is a real rating - a player
        // the coach judged as a zero - and stays distinct from "nobody has
        // rated this player", which is null.
        return $sawAValue ? 0 : null;
    }

    /**
     * Read one attribute off a roster player, tolerating a row that simply
     * does not carry it - a query with a narrowed column list, or a stub.
     */
    private static function attribute($player, string $key)
    {
        if ($player === null) {
            return null;
        }

        if ($player instanceof \Illuminate\Database\Eloquent\Model) {
            return $player->getAttribute($key);
        }

        return (is_object($player) && property_exists($player, $key)) ? $player->{$key} : null;
    }

    /**
     * A rating as a number, or null when nothing usable is stored.
     *
     * '' and non-numeric text both mean "not recorded".
     */
    private static function numericRating($value): ?float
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
}
