<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooSellingPlans\Wp;

use wpdb;

/** Work on one order or subscription that two requests must not do at the same time: a payment page and its webhook, two crons. */
final class Once
{
    /**
     * @template T
     * @param callable(): T $work which reads what it decides on itself, past the caches
     * @param int $wait seconds to wait for somebody else who is at it
     * @return T|null null when they were still at it
     */
    public static function at(string $what, int $id, callable $work, int $wait = 0): mixed
    {
        global $wpdb;
        if (!$wpdb instanceof wpdb) {
            return null;
        }
        $lock = "{$wpdb->prefix}wcsp_{$what}_{$id}";
        // MySQL answers 0 when somebody else still has it, and NULL for an error.
        if (in_array($wpdb->get_var((string) $wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, $wait)), [null, '0'], true)) {
            return null;
        }
        try {
            return $work();
        } finally {
            $wpdb->query((string) $wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }
}
