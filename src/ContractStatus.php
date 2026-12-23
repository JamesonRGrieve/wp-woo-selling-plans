<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooSellingPlans;

/** Where a subscription contract stands. */
enum ContractStatus: string
{
    /** Renews on its next billing date. */
    case Active = 'active';
    /** Kept, but doesn't renew until resumed. */
    case Paused = 'paused';
    /** A renewal wasn't paid; it is retried until the attempts run out. */
    case PastDue = 'past_due';
    /** Ended by the customer or the shop. */
    case Cancelled = 'cancelled';
    /** Ran its plan's billing cycles. */
    case Expired = 'expired';

    public function open(): bool
    {
        return $this === self::Active || $this === self::Paused || $this === self::PastDue;
    }
}
