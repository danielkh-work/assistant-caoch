<?php

namespace Tests\Feature;

use App\Models\BenchPlayer;
use App\Models\PersionalGrouping;
use App\Services\RppFeature;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Two things that used to mean "0" and should not have.
 *
 * A bench player with no rating scored as 0 in the engine while the screen
 * showed a rating inherited from the roster, and a group with a NULL status
 * counted as active in one code path and inactive in another.
 */
class RppValueResolutionTest extends TestCase
{
    use DatabaseTransactions;

    /** A BenchPlayer that is not persisted; only the rpp fields matter here. */
    private function bench(?int $ownRpp, ?int $inheritedRpp = null): BenchPlayer
    {
        $bench = new BenchPlayer();
        $bench->rpp = $ownRpp;

        if ($inheritedRpp !== null) {
            $parent = new \stdClass();
            $parent->rpp = $inheritedRpp;
            $bench->setRelation('player', (object) $parent);
        }

        return $bench;
    }

    /**
     * A BenchPlayer whose roster player carries the given rpp/ofp pair.
     * Values are passed as raw column text, blanks included.
     */
    private function benchWithRoster($ownRpp, $rosterRpp, $rosterOfp): BenchPlayer
    {
        $bench = new BenchPlayer();
        $bench->rpp = $ownRpp;

        $parent = new \stdClass();
        $parent->rpp = $rosterRpp;
        $parent->ofp = $rosterOfp;
        $bench->setRelation('player', $parent);

        return $bench;
    }

    // ── Legacy ofp ──────────────────────────────────────────────

    public function test_a_roster_rating_left_in_legacy_ofp_is_used(): void
    {
        // The Jan-2026 migration added `rpp` without backfilling it, so older
        // ratings sit in `ofp` alone. 135 bench rows on the dev database are
        // in exactly this state and scored as unrated.
        $this->assertSame(
            7,
            RppFeature::effectivePlayerRpp($this->benchWithRoster('', '', '7')),
            'A rating recorded before the column rename must still reach the engine.'
        );
    }

    public function test_rpp_is_preferred_over_legacy_ofp(): void
    {
        $this->assertSame(
            4,
            RppFeature::effectivePlayerRpp($this->benchWithRoster('', '4', '10')),
            'The current column wins; ofp is only a fallback.'
        );
    }

    public function test_a_fractional_legacy_rating_is_rounded_to_keep_the_integer_contract(): void
    {
        $this->assertSame(6, RppFeature::effectivePlayerRpp($this->benchWithRoster('', '', '6.03')));
        $this->assertSame(7, RppFeature::effectivePlayerRpp($this->benchWithRoster('', '', '6.7')));
    }

    // ── Blank is missing, not zero ──────────────────────────────

    public function test_a_blank_bench_rating_with_no_roster_rating_is_missing_not_zero(): void
    {
        // These columns store '' rather than NULL, so the old null check never
        // fired and every blank row scored as a recorded zero.
        $this->assertNull(
            RppFeature::effectivePlayerRpp($this->benchWithRoster('', '', '')),
            'An empty string is an absent rating, not a recorded 0.'
        );
    }

    public function test_non_numeric_text_counts_as_missing(): void
    {
        $this->assertNull(RppFeature::effectivePlayerRpp($this->benchWithRoster('N/A', '', '')));
    }

    public function test_a_recorded_zero_still_reads_as_zero_alongside_blanks(): void
    {
        $this->assertSame(
            0,
            RppFeature::effectivePlayerRpp($this->benchWithRoster('0', '', '')),
            'A deliberate 0 must survive the blank handling.'
        );
    }

    public function test_a_roster_player_without_an_ofp_column_is_handled(): void
    {
        // A narrowed column list, or a stub, must not blow up the resolver.
        $bench = new BenchPlayer();
        $bench->rpp = '';
        $parent = new \stdClass();
        $parent->rpp = '5';
        $bench->setRelation('player', $parent);

        $this->assertSame(5, RppFeature::effectivePlayerRpp($bench));
    }

    public function test_a_recorded_rating_is_used_as_is(): void
    {
        $this->assertSame(42, RppFeature::effectivePlayerRpp($this->bench(42)));
    }

    public function test_a_zero_bench_rating_falls_back_to_the_roster_rating(): void
    {
        // This is what BenchPlayerController showed the coach all along, while
        // the calculator read the raw 0.
        $this->assertSame(
            55,
            RppFeature::effectivePlayerRpp($this->bench(0, 55)),
            'The engine must resolve the same rating the screen shows.'
        );
    }

    public function test_a_genuine_zero_stays_zero_and_is_not_treated_as_missing(): void
    {
        $this->assertSame(
            0,
            RppFeature::effectivePlayerRpp($this->bench(0)),
            'A stored 0 is a real rating, not absent data.'
        );
    }

    public function test_no_rating_anywhere_resolves_to_null_not_zero(): void
    {
        $this->assertNull(
            RppFeature::effectivePlayerRpp($this->bench(null)),
            'Missing data must be distinguishable from a rating of 0.'
        );
    }

    public function test_a_null_bench_player_resolves_to_null(): void
    {
        $this->assertNull(RppFeature::effectivePlayerRpp(null));
    }

    // ── Group status ────────────────────────────────────────────

    public function test_a_null_group_status_resolves_to_inactive_everywhere(): void
    {
        $this->assertSame(PersionalGrouping::STATUS_INACTIVE, PersionalGrouping::normalizeStatus(null));
        $this->assertFalse(PersionalGrouping::statusIsActive(null));
    }

    public function test_an_empty_or_whitespace_status_resolves_to_inactive(): void
    {
        $this->assertFalse(PersionalGrouping::statusIsActive(''));
        $this->assertFalse(PersionalGrouping::statusIsActive('   '));
    }

    public function test_status_matching_ignores_case_and_padding(): void
    {
        $this->assertTrue(PersionalGrouping::statusIsActive('Active'));
        $this->assertTrue(PersionalGrouping::statusIsActive(' ACTIVE '));
    }

    public function test_draft_is_not_active(): void
    {
        $this->assertFalse(PersionalGrouping::statusIsActive(PersionalGrouping::STATUS_DRAFT));
    }
}
