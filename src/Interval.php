<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooSellingPlans;

use DateTimeImmutable;
use InvalidArgumentException;

/** A billing interval unit. */
enum Interval: string
{
    case Day = 'day';
    case Week = 'week';
    case Month = 'month';
    case Year = 'year';

    /**
     * The date `$count` units after `$from`. Months and years keep the anchor day (the day of the month billing
     * started on), clamped to the month's last day: a plan begun on 31 January bills on 28 (or 29) February,
     * then 31 March.
     */
    public function add(DateTimeImmutable $from, int $count, ?int $anchorDay = null): DateTimeImmutable
    {
        if ($count < 1) {
            throw new InvalidArgumentException('An interval count is at least 1.');
        }
        if ($this === self::Day || $this === self::Week) {
            return $from->modify(sprintf('+%d days', $this === self::Day ? $count : 7 * $count));
        }
        $months = $this === self::Month ? $count : 12 * $count;
        $index = (int) $from->format('Y') * 12 + (int) $from->format('n') - 1 + $months;
        $year = intdiv($index, 12);
        $month = $index % 12 + 1;
        $first = $from->setDate($year, $month, 1);
        $day = min($anchorDay ?? (int) $from->format('j'), (int) $first->format('t'));

        return $from->setDate($year, $month, $day);
    }
}
