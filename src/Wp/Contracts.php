<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooSellingPlans\Wp;

use DateTimeImmutable;
use InvalidArgumentException;
use WooSellingPlans\Contract;
use WooSellingPlans\ContractStatus;
use WP_Post;

/**
 * Subscription contracts, stored as `wcsp_contract` posts with the contract as JSON plus the fields queries need
 * (customer, status, next billing time in UTC). The PHP API is idempotent: saving the contract a post already
 * holds writes nothing.
 *
 * ```php
 * Contracts::upsert('shopify:gid://shopify/SubscriptionContract/7', $contract);
 * foreach (Contracts::forCustomer($userId) as $id => $contract) { … }
 * ```
 */
final class Contracts
{
    public const POST_TYPE = 'wcsp_contract';
    public const DATA = '_wcsp_data';
    public const CUSTOMER = '_wcsp_customer';
    public const STATUS = '_wcsp_status';
    public const NEXT = '_wcsp_next';
    public const EXTERNAL = '_wcsp_external';
    /** The renewal order waiting for payment, if any. */
    public const PENDING = '_wcsp_pending';
    private const DOMAIN = 'wp-woo-selling-plans';

    public static function register(): void
    {
        register_post_type(self::POST_TYPE, [
            'labels' => [
                'name' => __('Subscriptions', self::DOMAIN),
                'singular_name' => __('Subscription', self::DOMAIN),
                'edit_item' => __('Subscription', self::DOMAIN),
                'search_items' => __('Search subscriptions', self::DOMAIN),
                'not_found' => __('No subscriptions yet.', self::DOMAIN),
            ],
            'public' => false,
            'show_ui' => true,
            'show_in_menu' => 'woocommerce',
            'supports' => [''],
            'capability_type' => 'shop_order',
            'capabilities' => ['create_posts' => 'do_not_allow'],
            'map_meta_cap' => true,
        ]);
    }

    public static function get(int $id): ?Contract
    {
        $post = get_post($id);

        return $post instanceof WP_Post && $post->post_type === self::POST_TYPE ? Contract::fromJson(get_post_meta($id, self::DATA, true)) : null;
    }

    public static function find(string $externalId): ?int
    {
        return self::ids([self::EXTERNAL => $externalId], 1)[0] ?? null;
    }

    /** @return array<int, Contract> by post ID, newest first */
    public static function forCustomer(int $customerId): array
    {
        return self::load(self::ids([self::CUSTOMER => (string) $customerId], -1));
    }

    /**
     * Contracts with a billing due by `$now`, oldest due first.
     *
     * @return array<int, Contract>
     */
    public static function due(DateTimeImmutable $now, int $limit = 50): array
    {
        $ids = get_posts([
            'post_type' => self::POST_TYPE,
            'post_status' => 'publish',
            'fields' => 'ids',
            'numberposts' => $limit,
            'meta_key' => self::NEXT,
            'orderby' => 'meta_value',
            'order' => 'ASC',
            'meta_query' => [
                ['key' => self::STATUS, 'value' => [ContractStatus::Active->value, ContractStatus::PastDue->value], 'compare' => 'IN'],
                ['key' => self::NEXT, 'value' => Contract::time($now), 'compare' => '<='],
            ],
        ]);

        return self::load(array_values(array_filter($ids, is_int(...))));
    }

    /**
     * Saves a contract into a post (a new one when `$id` is null) and returns its ID; writes nothing when it holds
     * that contract already.
     */
    public static function save(Contract $contract, ?int $id = null): int
    {
        $current = $id === null ? null : self::get($id);
        if ($id !== null && $current !== null && $current->equals($contract)) {
            return $id;
        }
        if ($id === null) {
            $id = wp_insert_post(['post_type' => self::POST_TYPE, 'post_status' => 'publish', 'post_author' => $contract->customerId], true);
            if (!is_int($id)) {
                throw new InvalidArgumentException('The subscription could not be saved.');
            }
            wp_update_post(['ID' => $id, 'post_title' => sprintf(
                /* translators: %d: subscription number */
                __('Subscription #%d', self::DOMAIN),
                $id,
            )]);
        }
        if ($id < 1) {
            throw new InvalidArgumentException('The subscription could not be saved.');
        }
        update_post_meta($id, self::DATA, wp_slash($contract->toJson()));
        update_post_meta($id, self::CUSTOMER, (string) $contract->customerId);
        update_post_meta($id, self::STATUS, $contract->status->value);
        update_post_meta($id, self::NEXT, Contract::time($contract->nextBillingAt));
        if ($contract->externalId === null) {
            delete_post_meta($id, self::EXTERNAL);
        } else {
            update_post_meta($id, self::EXTERNAL, $contract->externalId);
        }
        if ($current !== null && $current->status !== $contract->status) {
            do_action('wp_woo_selling_plans_status', $id, $contract, $current->status);
        }

        return $id;
    }

    /**
     * Saves the contract mirrored from `$externalId`, creating it the first time.
     *
     * @api
     */
    public static function upsert(string $externalId, Contract $contract): int
    {
        if ($contract->externalId !== $externalId) {
            throw new InvalidArgumentException('The contract carries a different external ID.');
        }

        return self::save($contract, self::find($externalId));
    }

    /** The renewal order waiting on payment for this contract, or 0. */
    public static function pending(int $id): int
    {
        $order = get_post_meta($id, self::PENDING, true);

        return is_numeric($order) ? (int) $order : 0;
    }

    public static function setPending(int $id, int $orderId): void
    {
        if ($orderId > 0) {
            update_post_meta($id, self::PENDING, (string) $orderId);
        } elseif ($id > 0) {
            delete_post_meta($id, self::PENDING);
        }
    }

    /**
     * @param array<string, string> $meta
     * @return list<int>
     */
    private static function ids(array $meta, int $limit): array
    {
        $query = ['post_type' => self::POST_TYPE, 'post_status' => 'publish', 'fields' => 'ids', 'numberposts' => $limit, 'orderby' => 'ID', 'order' => 'DESC', 'meta_query' => []];
        foreach ($meta as $key => $value) {
            $query['meta_query'][] = ['key' => $key, 'value' => $value];
        }

        return array_values(array_filter(get_posts($query), is_int(...)));
    }

    /**
     * @param list<int> $ids
     * @return array<int, Contract>
     */
    private static function load(array $ids): array
    {
        $contracts = [];
        foreach ($ids as $id) {
            $contract = self::get($id);
            if ($contract !== null) {
                $contracts[$id] = $contract;
            }
        }

        return $contracts;
    }
}
