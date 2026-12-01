<?php

namespace Tests\Unit;

use App\Services\GlobalPlayVisibility;
use PHPUnit\Framework\TestCase;

/**
 * The mismatch rule on its own. It has to agree exactly with what
 * applyPlayerCountFilter() leaves in the listing, because the two are what
 * stop a league being offered a play it would then be refused.
 */
class GlobalPlayVisibilityTest extends TestCase
{
    /** @test */
    public function a_play_built_for_a_different_count_is_a_mismatch()
    {
        $this->assertTrue(GlobalPlayVisibility::isMismatched(12, 11));
        $this->assertTrue(GlobalPlayVisibility::isMismatched(11, 12));
    }

    /** @test */
    public function a_play_built_for_the_same_count_is_not_a_mismatch()
    {
        $this->assertFalse(GlobalPlayVisibility::isMismatched(11, 11));
        $this->assertFalse(GlobalPlayVisibility::isMismatched(12, 12));
    }

    /** @test */
    public function an_untagged_play_is_never_a_mismatch()
    {
        $this->assertFalse(GlobalPlayVisibility::isMismatched(null, 11));
        $this->assertFalse(GlobalPlayVisibility::isMismatched(null, 12));
    }

    /** @test */
    public function a_league_with_no_player_count_never_has_a_mismatch()
    {
        $this->assertFalse(GlobalPlayVisibility::isMismatched(11, null));
        $this->assertFalse(GlobalPlayVisibility::isMismatched(12, null));
        $this->assertFalse(GlobalPlayVisibility::isMismatched(null, null));
    }

    /** @test */
    public function a_zero_count_is_treated_as_unset_rather_than_a_real_count()
    {
        // number_of_players is a plain nullable integer, so an unfilled league
        // can arrive as 0 as easily as NULL. Neither is a count to match on.
        $this->assertFalse(GlobalPlayVisibility::isMismatched(11, 0));
        $this->assertFalse(GlobalPlayVisibility::isMismatched(0, 11));
    }
}
