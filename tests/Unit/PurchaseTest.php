<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooSellingPlans\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WooSellingPlans\Interval;
use WooSellingPlans\Plan;
use WooSellingPlans\Purchase;

final class PurchaseTest extends TestCase
{
    public function testAPurchaseIsOnceOrOnAPlanOfferedOnTheProduct(): void
    {
        $plan = new Plan('Monthly', Interval::Month, productIds: [41]);

        self::assertSame(Purchase::Allowed, Purchase::of(false, null, false, 41), 'once');
        self::assertSame(Purchase::Allowed, Purchase::of(true, $plan, false, 41));
        self::assertSame(Purchase::Allowed, Purchase::of(true, $plan, true, 57, 41), 'a variation of a product the plan is offered on');
        self::assertSame(Purchase::NotOnThatPlan, Purchase::of(true, $plan, false, 42), 'another product');
        self::assertSame(Purchase::NotOnThatPlan, Purchase::of(true, null, false, 41), 'a plan that is gone');
        self::assertSame(Purchase::NotOnThatPlan, Purchase::of(true, new Plan('Monthly', Interval::Month, productIds: [41], enabled: false), false, 41), 'a plan switched off');
    }

    public function testAProductSoldOnAPlanOnlyIsNotSoldOnce(): void
    {
        self::assertSame(Purchase::NeedsAPlan, Purchase::of(false, null, true, 41));
    }

    public function testAPlanOfferedOnOneVariationIsNotOfferedOnTheOthers(): void
    {
        $plan = new Plan('Monthly', Interval::Month, productIds: [57]);

        self::assertSame(Purchase::Allowed, Purchase::of(true, $plan, true, 57, 41));
        self::assertSame(Purchase::NotOnThatPlan, Purchase::of(true, $plan, true, 58, 41));
    }
}
