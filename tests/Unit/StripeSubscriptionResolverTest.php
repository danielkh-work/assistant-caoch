<?php

namespace Tests\Unit;

use App\Services\StripeSubscriptionResolver;
use Stripe\Subscription;
use Tests\TestCase;

/**
 * Phase 5: verified directly against a real Stripe test-mode account that,
 * as of API version 2026-11-18.endive, current_period_start/end are no
 * longer present on the Subscription object - only on each subscription
 * item. This test locks that shape in so a future SDK/account change can't
 * silently reintroduce the bug this phase found (resolve() would otherwise
 * return starts_at/expires_at = null for every real subscription, breaking
 * the grace-period anchor entirely).
 */
class StripeSubscriptionResolverTest extends TestCase
{
    private function subscriptionWithItemLevelDates(int $start, int $end): Subscription
    {
        return Subscription::constructFrom([
            'id' => 'sub_item_level',
            'object' => 'subscription',
            'customer' => 'cus_item_level',
            'status' => 'active',
            // Deliberately absent at the top level - current real shape.
            'items' => [
                'object' => 'list',
                'data' => [[
                    'id' => 'si_1',
                    'current_period_start' => $start,
                    'current_period_end' => $end,
                    'price' => ['id' => 'price_pro_monthly', 'nickname' => 'Pro Monthly'],
                ]],
            ],
            'latest_invoice' => ['id' => 'in_1', 'status' => 'paid'],
        ]);
    }

    /** @test */
    public function it_reads_period_dates_from_the_subscription_item_not_the_subscription_top_level()
    {
        $start = 1700000000;
        $end = 1702592000;

        $snapshot = (new StripeSubscriptionResolver())->resolve($this->subscriptionWithItemLevelDates($start, $end));

        $this->assertNotNull($snapshot['starts_at'], 'starts_at must not be null when only the item carries the dates');
        $this->assertNotNull($snapshot['expires_at'], 'expires_at must not be null when only the item carries the dates');
        $this->assertEquals($start, $snapshot['starts_at']->getTimestamp());
        $this->assertEquals($end, $snapshot['expires_at']->getTimestamp());
    }
}
