<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooSellingPlans\Wp;

use InvalidArgumentException;
use WC_Product;
use WooSellingPlans\Plan;
use WP_Post;

/**
 * Selling plans, stored as `wcsp_plan` posts (the post title is the plan's name). The PHP API is idempotent:
 * saving the plan a post already holds writes nothing.
 *
 * ```php
 * $id = Plans::upsert('shopify:gid://shopify/SellingPlan/1', new Plan('Monthly, 10% off', Interval::Month, discount: 10.0, productIds: [41]));
 * ```
 */
final class Plans
{
    public const POST_TYPE = 'wcsp_plan';
    public const DATA = '_wcsp_plan';
    public const EXTERNAL = '_wcsp_external';
    /** Product or variation meta: '1' when it is sold on a plan only, never as a one-time purchase. */
    public const ONLY = '_wcsp_only';
    private const DOMAIN = 'wp-woo-selling-plans';

    /** @var array<int, Plan>|null */
    private static ?array $all = null;

    public static function register(): void
    {
        register_post_type(self::POST_TYPE, [
            'labels' => [
                'name' => __('Selling plans', self::DOMAIN),
                'singular_name' => __('Selling plan', self::DOMAIN),
                'add_new_item' => __('Add selling plan', self::DOMAIN),
                'edit_item' => __('Edit selling plan', self::DOMAIN),
                'search_items' => __('Search selling plans', self::DOMAIN),
                'not_found' => __('No selling plans yet.', self::DOMAIN),
            ],
            'public' => false,
            'show_ui' => true,
            'show_in_menu' => 'woocommerce',
            'supports' => ['title'],
            'capability_type' => 'product',
            'map_meta_cap' => true,
        ]);
    }

    public static function get(int $id): ?Plan
    {
        $post = get_post($id);

        return $post instanceof WP_Post && $post->post_type === self::POST_TYPE && $post->post_status === 'publish'
            ? Plan::fromJson(get_post_meta($id, self::DATA, true))
            : null;
    }

    public static function find(string $externalId): ?int
    {
        $ids = get_posts(['post_type' => self::POST_TYPE, 'post_status' => 'any', 'fields' => 'ids', 'numberposts' => 1, 'meta_key' => self::EXTERNAL, 'meta_value' => $externalId]);
        $id = $ids[0] ?? null;

        return is_int($id) ? $id : null;
    }

    /**
     * Every published plan, by post ID.
     *
     * @return array<int, Plan>
     */
    public static function all(): array
    {
        if (self::$all === null) {
            self::$all = [];
            foreach (get_posts(['post_type' => self::POST_TYPE, 'post_status' => 'publish', 'fields' => 'ids', 'numberposts' => -1, 'orderby' => 'ID', 'order' => 'ASC']) as $id) {
                $plan = self::get($id);
                if ($plan !== null) {
                    self::$all[$id] = $plan;
                }
            }
        }

        return self::$all;
    }

    /**
     * The plans a product (or variation, through its parent) can be bought on.
     *
     * @return array<int, Plan>
     */
    public static function forProduct(int $productId, int $parentId = 0): array
    {
        $same = Same::products($productId, $parentId);

        return array_filter(self::all(), static fn(Plan $plan): bool => $plan->offers($productId, $parentId, $same));
    }

    /** Whether the product (or a variation, itself or through its parent) is sold on a plan only. */
    public static function only(WC_Product $product): bool
    {
        if ($product->get_meta(self::ONLY, true, 'edit') === '1') {
            return true;
        }
        $parent = $product->get_parent_id() > 0 ? wc_get_product($product->get_parent_id()) : null;

        return $parent instanceof WC_Product && $parent->get_meta(self::ONLY, true, 'edit') === '1';
    }

    /**
     * Sells the product (or variation) on a plan only, or once as well, on the product object without saving it; returns
     * whether anything changed.
     */
    public static function applyOnly(WC_Product $product, bool $only): bool
    {
        if (($product->get_meta(self::ONLY, true, 'edit') === '1') === $only) {
            return false;
        }
        if ($only) {
            $product->update_meta_data(self::ONLY, '1');
        } else {
            $product->delete_meta_data(self::ONLY);
        }

        return true;
    }

    /**
     * Saves a plan into a post (a new one when `$id` is null) and returns its ID; writes nothing when it holds
     * that plan already.
     */
    public static function save(Plan $plan, ?int $id = null): int
    {
        $current = $id === null ? null : self::get($id);
        if ($id !== null && $current !== null && $current->equals($plan) && get_the_title($id) === $plan->name) {
            return $id;
        }
        $post = ['post_type' => self::POST_TYPE, 'post_status' => 'publish', 'post_title' => $plan->name];
        $saved = $id === null ? wp_insert_post($post, true) : wp_update_post(['ID' => $id] + $post, true);
        if (!is_int($saved)) {
            throw new InvalidArgumentException('The plan could not be saved.');
        }
        update_post_meta($saved, self::DATA, wp_slash($plan->toJson()));
        if ($plan->externalId === null) {
            delete_post_meta($saved, self::EXTERNAL);
        } else {
            update_post_meta($saved, self::EXTERNAL, $plan->externalId);
        }
        self::$all = null;

        return $saved;
    }

    /**
     * Saves the plan mirrored from `$externalId`, creating it the first time.
     *
     * @api
     */
    public static function upsert(string $externalId, Plan $plan): int
    {
        if ($plan->externalId !== $externalId) {
            throw new InvalidArgumentException('The plan carries a different external ID.');
        }

        return self::save($plan, self::find($externalId));
    }
}
