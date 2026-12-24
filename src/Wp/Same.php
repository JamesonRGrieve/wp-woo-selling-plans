<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooSellingPlans\Wp;

/**
 * Products that are the same goods under another ID: a product's translations, each a product of its own. A plan
 * offered on one is offered on all.
 * A translation plugin answers the filters (wp-woo-polylang does); without one, a product is only itself.
 */
final class Same
{
    /** @return list<int> the variation's other IDs, then its product's */
    public static function products(int $productId, int $parentId = 0): array
    {
        $same = [];
        foreach (array_unique(array_filter([$productId, $parentId])) as $id) {
            $same = [...$same, ...self::ids(apply_filters('wp_woo_same_products', [$id], $id), [$id])];
        }

        return array_values(array_diff(array_unique($same), [$productId, $parentId]));
    }

    /**
     * @param list<int> $own
     *
     * @return list<int>
     */
    private static function ids(mixed $answer, array $own): array
    {
        return array_values(array_unique([...$own, ...array_filter(is_array($answer) ? $answer : [], is_int(...))]));
    }
}
