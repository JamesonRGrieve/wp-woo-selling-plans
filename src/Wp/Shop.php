<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooSellingPlans\Wp;

use WC_Cart;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;
use WeakMap;
use WooSellingPlans\Contract;
use WooSellingPlans\ContractLine;
use WooSellingPlans\Plan;

/**
 * Buying on a plan. A product offered on plans shows "One-time purchase" and each plan on its page; a line bought
 * on a plan is priced by the plan (nothing during a trial), needs an account at checkout, and, once its order is
 * paid, starts a contract per plan holding that order's lines on it.
 */
final class Shop
{
    /** Add-to-cart field and cart item data: the plan's post ID. */
    public const FIELD = 'wcsp_plan';
    /** Order item meta: the plan a line was bought on. */
    public const ITEM_PLAN = '_wcsp_plan';
    /** Order meta: the contracts its payment started (comma-separated IDs), so it starts them once. */
    public const STARTED = '_wcsp_started';
    private const DOMAIN = 'wp-woo-selling-plans';

    /** @var WeakMap<WC_Product, true>|null products priced by a plan in this request */
    private static ?WeakMap $priced = null;

    public static function register(): void
    {
        add_action('woocommerce_before_add_to_cart_button', self::form(...));
        add_filter('woocommerce_add_cart_item_data', self::itemData(...), 10, 3);
        add_action('woocommerce_before_calculate_totals', self::prices(...), 25);
        add_filter('woocommerce_get_item_data', self::describe(...), 10, 2);
        add_filter('woocommerce_checkout_registration_required', self::accountRequired(...));
        add_action('woocommerce_checkout_create_order_line_item', self::markLine(...), 10, 3);
        add_action('woocommerce_order_status_processing', self::start(...));
        add_action('woocommerce_order_status_completed', self::start(...));
    }

    public static function form(): void
    {
        global $product;
        if (!$product instanceof WC_Product) {
            return;
        }
        $plans = Plans::forProduct($product->get_id());
        if ($plans === []) {
            return;
        }
        $price = (float) $product->get_price();
        echo '<fieldset class="wcsp-plans"><legend>' . esc_html__('How to buy', self::DOMAIN) . '</legend>';
        echo '<p><label><input type="radio" name="' . esc_attr(self::FIELD) . '" value="0" checked> ' . esc_html__('One-time purchase', self::DOMAIN) . '</label></p>';
        foreach ($plans as $id => $plan) {
            echo '<p><label><input type="radio" name="' . esc_attr(self::FIELD) . '" value="' . esc_attr((string) $id) . '"> '
                . esc_html(self::label($plan)) . ' — ' . wp_kses_post(wc_price($plan->unitPrice($price))) . '</label></p>';
        }
        echo '</fieldset>';
    }

    /** "Every 2 months, 14-day free trial, 6 deliveries": what the plan means, in words. */
    public static function label(Plan $plan): string
    {
        $every = match ($plan->interval->value) {
            /* translators: %d: how many days */
            'day' => sprintf(_n('Every day', 'Every %d days', $plan->count, self::DOMAIN), $plan->count),
            /* translators: %d: how many weeks */
            'week' => sprintf(_n('Every week', 'Every %d weeks', $plan->count, self::DOMAIN), $plan->count),
            /* translators: %d: how many months */
            'month' => sprintf(_n('Every month', 'Every %d months', $plan->count, self::DOMAIN), $plan->count),
            /* translators: %d: how many years */
            default => sprintf(_n('Every year', 'Every %d years', $plan->count, self::DOMAIN), $plan->count),
        };
        // A name that already says how often ("Every 2 weeks, 15% off") is not followed by the interval again.
        $parts = $plan->name === '' ? [] : [$plan->name];
        if (mb_stripos($plan->name, $every) === false) {
            $parts[] = $every;
        }
        if ($plan->trialDays > 0) {
            /* translators: %d: trial length in days */
            $parts[] = sprintf(_n('%d-day free trial', '%d-day free trial', $plan->trialDays, self::DOMAIN), $plan->trialDays);
        }
        if ($plan->maxCycles !== null) {
            /* translators: %d: how many billings */
            $parts[] = sprintf(_n('%d billing', '%d billings', $plan->maxCycles, self::DOMAIN), $plan->maxCycles);
        }

        return implode(', ', $parts);
    }

    /**
     * The plan chosen on the product page, when the product (or its parent) is offered on it.
     *
     * @return array<array-key, mixed>|mixed
     */
    public static function itemData(mixed $data, mixed $productId, mixed $variationId): mixed
    {
        // WooCommerce's add-to-cart handler reads the same request; the product form carries no nonce.
        // phpcs:ignore WordPress.Security.NonceVerification
        $chosen = $_REQUEST[self::FIELD] ?? null;
        if (!is_array($data) || !is_numeric($chosen) || (int) $chosen < 1 || !is_numeric($productId)) {
            return $data;
        }
        $plan = Plans::get((int) $chosen);
        $variation = is_numeric($variationId) ? (int) $variationId : 0;
        if ($plan !== null && $plan->offers($variation > 0 ? $variation : (int) $productId, (int) $productId)) {
            $data[self::FIELD] = (int) $chosen;
        }

        return $data;
    }

    /** Lines on a plan are priced by it: nothing while it has a trial (the first billing comes after). */
    public static function prices(mixed $cart): void
    {
        if (!$cart instanceof WC_Cart) {
            return;
        }
        self::$priced ??= new WeakMap();
        foreach ($cart->get_cart() as $line) {
            $plan = is_array($line) ? self::planOf($line) : null;
            $product = is_array($line) ? $line['data'] ?? null : null;
            if ($plan === null || !$product instanceof WC_Product || isset(self::$priced[$product])) {
                continue;
            }
            self::$priced[$product] = true;
            $product->set_price((string) ($plan->trialDays > 0 ? 0.0 : $plan->unitPrice((float) $product->get_price())));
        }
    }

    /** @return array<array-key, mixed>|mixed */
    public static function describe(mixed $data, mixed $line): mixed
    {
        $plan = is_array($line) ? self::planOf($line) : null;
        if (!is_array($data) || $plan === null) {
            return $data;
        }
        $data[] = ['key' => __('Subscription', self::DOMAIN), 'value' => self::label($plan)];

        return $data;
    }

    /**
     * A subscription belongs to an account, so a cart with one needs the buyer signed in or registering. WooCommerce
     * also asks while it registers its Store API routes, when there is no cart yet: the answer is then unchanged.
     */
    public static function accountRequired(mixed $required): mixed
    {
        /** @var WC_Cart|null $cart */
        $cart = WC()->cart;
        if ($cart === null) {
            return $required;
        }
        foreach ($cart->get_cart() as $line) {
            if (is_array($line) && self::planOf($line) !== null) {
                return true;
            }
        }

        return $required;
    }

    public static function markLine(mixed $item, mixed $key, mixed $line): void
    {
        $plan = is_array($line) ? $line[self::FIELD] ?? null : null;
        if ($item instanceof WC_Order_Item_Product && is_int($plan)) {
            $item->add_meta_data(self::ITEM_PLAN, (string) $plan, true);
        }
    }

    /** A paid order with plan lines starts one contract per plan (once). */
    public static function start(mixed $orderId): void
    {
        $order = is_numeric($orderId) ? wc_get_order((int) $orderId) : null;
        if (!$order instanceof WC_Order || $order->get_meta(Renewals::RENEWAL) === '1' || $order->get_meta(self::STARTED) !== '' || $order->get_customer_id() < 1) {
            return;
        }
        $byPlan = [];
        foreach ($order->get_items() as $item) {
            if (!$item instanceof WC_Order_Item_Product) {
                continue;
            }
            $planId = $item->get_meta(self::ITEM_PLAN);
            $product = $item->get_product();
            if (!is_numeric($planId) || !$product instanceof WC_Product) {
                continue;
            }
            $plan = Plans::get((int) $planId);
            if ($plan !== null) {
                $byPlan[(int) $planId][] = new ContractLine($product->get_id(), max(1, $item->get_quantity()), $plan->unitPrice((float) $product->get_price('edit')));
            }
        }
        $started = [];
        foreach ($byPlan as $planId => $lines) {
            $plan = Plans::get($planId);
            if ($plan === null) {
                continue;
            }
            $token = apply_filters('wp_woo_selling_plans_payment_token', '', $order);
            $contract = Contract::start($plan, $planId, $order->get_customer_id(), $lines, Renewals::now(), $order->get_currency(), $order->get_payment_method(), is_string($token) ? $token : '');
            $id = Contracts::save($contract);
            $started[] = $id;
            $order->add_order_note(sprintf(
                /* translators: %d: subscription number */
                __('Started subscription #%d.', self::DOMAIN),
                $id,
            ));
        }
        $order->update_meta_data(self::STARTED, $started === [] ? '-' : implode(',', $started));
        $order->save();
    }

    /** @param array<array-key, mixed> $line */
    private static function planOf(array $line): ?Plan
    {
        $id = $line[self::FIELD] ?? null;

        return is_int($id) ? Plans::get($id) : null;
    }
}
