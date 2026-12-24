<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooSellingPlans;

/** Whether a product may be bought the way a buyer asks: once, or on a plan. */
enum Purchase
{
    case Allowed;
    /** Asked for on a plan that is gone, switched off or not offered on the product. */
    case NotOnThatPlan;
    /** Asked for once, while it is sold on a plan only. */
    case NeedsAPlan;

    /**
     * @param bool $onAPlan whether the buyer chose a plan, and $plan that plan, null when there is no such plan
     * @param bool $planOnly whether the product is sold on a plan only
     * @param list<int> $same other IDs of the same goods (translations)
     */
    public static function of(bool $onAPlan, ?Plan $plan, bool $planOnly, int $productId, int $parentId = 0, array $same = []): self
    {
        if ($onAPlan) {
            return $plan !== null && $plan->offers($productId, $parentId, $same) ? self::Allowed : self::NotOnThatPlan;
        }

        return $planOnly ? self::NeedsAPlan : self::Allowed;
    }
}
