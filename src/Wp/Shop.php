<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooSellingPlans\Wp;

use WC_Cart;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;
use WC_Product_Variable;
use WeakMap;
use WooSellingPlans\Contract;
use WooSellingPlans\ContractLine;
use WooSellingPlans\Plan;
use WooSellingPlans\Purchase;

/**
 * Buying on a plan. A product offered on plans shows "One-time purchase" and each plan on its page (only the plans when
 * it is sold on a plan only, which the cart and checkout enforce); a line bought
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
    /** Shows the ways to buy the chosen variation, at its price, and picks the first when the picked one isn't for it. */
    private const SCRIPT = <<<'JS'
        jQuery(function ($) {
            $('.wcsp-plans').closest('form').on('found_variation', function (event, variation) {
                var ways = $(this).find('.wcsp-plans p');
                ways.each(function () {
                    var way = $(this), prices = way.data('wcsp-prices') || {}, id = String(variation.variation_id);
                    var offered = Object.prototype.hasOwnProperty.call(prices, id);
                    way.toggle(offered).find('input').prop('disabled', !offered);
                    if (offered && prices[id]) {
                        way.find('.wcsp-price').html(prices[id]);
                    }
                });
                if (!ways.find('input:checked:enabled').length) {
                    ways.find('input:enabled').first().prop('checked', true);
                }
            });
        });
        JS;

    /** @var WeakMap<WC_Product, true>|null products priced by a plan in this request */
    private static ?WeakMap $priced = null;

    public static function register(): void
    {
        add_action('woocommerce_before_add_to_cart_button', self::form(...));
        add_filter('woocommerce_add_to_cart_validation', self::validate(...), 20, 6);
        add_action('woocommerce_check_cart_items', self::check(...), 10, 0);
        add_filter('woocommerce_add_cart_item_data', self::itemData(...), 10, 3);
        add_filter('woocommerce_order_again_cart_item_data', self::again(...), 10, 2);
        add_action('woocommerce_before_calculate_totals', self::prices(...), 25);
        add_filter('woocommerce_get_item_data', self::describe(...), 10, 2);
        add_filter('woocommerce_checkout_registration_required', self::accountRequired(...));
        add_action('woocommerce_checkout_create_order_line_item', self::markLine(...), 10, 3);
        add_action('woocommerce_order_status_processing', self::start(...));
        add_action('woocommerce_order_status_completed', self::start(...));
    }

    /**
     * The ways to buy the product: once, unless it is sold on a plan only, and each plan it is offered on. A variable
     * product lists the plans of all its variations; the script shows those of the chosen one, at its price.
     */
    public static function form(): void
    {
        global $product;
        if (!$product instanceof WC_Product) {
            return;
        }
        $variations = $product instanceof WC_Product_Variable ? self::variations($product) : [];
        $plans = Plans::forProduct($product->get_id());
        foreach (array_keys($variations) as $id) {
            $plans += Plans::forProduct($id, $product->get_id());
        }
        if ($plans === []) {
            return;
        }
        ksort($plans);
        $checked = ' checked';
        echo '<fieldset class="wcsp-plans"><legend>' . esc_html__('How to buy', self::DOMAIN) . '</legend>';
        $once = array_keys(array_filter($variations, static fn(WC_Product $variation): bool => !Plans::only($variation)));
        if ($variations === [] ? !Plans::only($product) : $once !== []) {
            echo '<p' . self::forVariations($variations === [] ? [] : array_fill_keys($once, '')) . '><label><input type="radio" name="' . esc_attr(self::FIELD) . '" value="0" checked> ' . esc_html__('One-time purchase', self::DOMAIN) . '</label></p>';
            $checked = '';
        }
        foreach ($plans as $id => $plan) {
            $prices = [];
            foreach ($variations as $variationId => $variation) {
                if ($plan->offers($variationId, $product->get_id(), Same::products($variationId, $product->get_id()))) {
                    $prices[$variationId] = wc_price($plan->unitPrice((float) $variation->get_price()));
                }
            }
            echo '<p' . self::forVariations($prices) . '><label><input type="radio" name="' . esc_attr(self::FIELD) . '" value="' . esc_attr((string) $id) . '"' . $checked . '> '
                . esc_html(self::label($plan)) . ' — <span class="wcsp-price">' . wp_kses_post(wc_price($plan->unitPrice((float) $product->get_price()))) . '</span></label></p>';
            $checked = '';
        }
        echo '</fieldset>';
        if ($variations !== []) {
            wp_print_inline_script_tag(self::SCRIPT);
        }
    }

    /**
     * Refuses a purchase that isn't one the product allows: once when it is sold on a plan only, or on a plan that isn't
     * offered on it.
     */
    public static function validate(mixed $passed, mixed $productId, mixed $quantity = 1, mixed $variationId = 0, mixed $variation = [], mixed $data = []): mixed
    {
        if ($passed === false || !is_numeric($productId)) {
            return $passed;
        }
        $id = is_numeric($variationId) && (int) $variationId > 0 ? (int) $variationId : (int) $productId;
        $product = wc_get_product($id);
        if (!$product instanceof WC_Product) {
            return $passed;
        }
        // An order placed again brings its plan along.
        return self::allows($product, self::planId($data) ?? self::chosen(), $id, (int) $productId) ? $passed : false;
    }

    /** Whether the product may be bought on the plan (0: once), with a notice when it may not. */
    private static function allows(WC_Product $product, int $planId, int $id, int $parentId): bool
    {
        $problem = Purchase::of($planId > 0, $planId > 0 ? Plans::get($planId) : null, Plans::only($product), $id, $parentId, Same::products($id, $parentId));
        if ($problem === Purchase::Allowed) {
            return true;
        }
        wc_add_notice(esc_html(sprintf(
            $problem === Purchase::NeedsAPlan
                /* translators: %s: product name */
                ? __('%s is sold by subscription only. Please choose a plan on its page.', self::DOMAIN)
                /* translators: %s: product name */
                : __('%s isn\'t offered on that plan. Please choose another.', self::DOMAIN),
            $product->get_name(),
        )), 'error');

        return false;
    }

    /**
     * An order placed again starts the same subscription, not a purchase without one.
     *
     * @return array<array-key, mixed>|mixed
     */
    public static function again(mixed $data, mixed $item): mixed
    {
        $plan = $item instanceof WC_Order_Item_Product ? $item->get_meta(self::ITEM_PLAN) : null;
        if (is_array($data) && is_numeric($plan) && (int) $plan > 0) {
            $data[self::FIELD] = (int) $plan;
        }

        return $data;
    }

    /**
     * The cart and checkout, blocks included, refuse a line bought once of a product sold on a plan only, and one on a plan
     * that has gone since: it would be sold once at another price, and start nothing.
     */
    public static function check(): void
    {
        /** @var WC_Cart|null $cart */
        $cart = WC()->cart;
        foreach ($cart === null ? [] : $cart->get_cart() as $line) {
            $product = is_array($line) ? $line['data'] ?? null : null;
            if (is_array($line) && $product instanceof WC_Product) {
                self::allows($product, self::planId($line) ?? 0, $product->get_id(), $product->get_parent_id() ?: $product->get_id());
            }
        }
    }

    /** @return array<int, WC_Product> the variations that can be bought, by ID */
    private static function variations(WC_Product_Variable $product): array
    {
        $variations = [];
        foreach ($product->get_visible_children() as $id) {
            $variation = wc_get_product($id);
            if ($variation instanceof WC_Product) {
                $variations[$variation->get_id()] = $variation;
            }
        }

        return $variations;
    }

    /**
     * The variations a way to buy is for, with its price for each.
     *
     * @param array<int, string> $prices
     */
    private static function forVariations(array $prices): string
    {
        return $prices === [] ? '' : ' data-wcsp-prices="' . esc_attr((string) wp_json_encode($prices)) . '"';
    }

    /** The plan chosen on the product page; 0 for none. */
    private static function chosen(): int
    {
        // WooCommerce's add-to-cart handler reads the same request; the product form carries no nonce.
        $chosen = $_REQUEST[self::FIELD] ?? null;

        return is_numeric($chosen) ? max(0, (int) $chosen) : 0;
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
        $chosen = self::chosen();
        if (!is_array($data) || $chosen === 0 || !is_numeric($productId)) {
            return $data;
        }
        $plan = Plans::get($chosen);
        $variation = is_numeric($variationId) ? (int) $variationId : 0;
        $id = $variation > 0 ? $variation : (int) $productId;
        if ($plan !== null && $plan->offers($id, (int) $productId, Same::products($id, (int) $productId))) {
            $data[self::FIELD] = $chosen;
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
        $plan = self::planId($line);
        if ($item instanceof WC_Order_Item_Product && $plan !== null) {
            $item->add_meta_data(self::ITEM_PLAN, (string) $plan, true);
        }
    }

    /** A paid order with plan lines starts one contract per plan (once). */
    public static function start(mixed $orderId): void
    {
        if (is_numeric($orderId) && (int) $orderId > 0) {
            Once::at('order', (int) $orderId, static fn(): null => self::startContracts((int) $orderId), 10);
        }
    }

    private static function startContracts(int $orderId): null
    {
        $order = wc_get_order($orderId);
        if ($order instanceof WC_Order) {
            $order->read_meta_data(true);
        }
        if (!$order instanceof WC_Order || $order->get_meta(Renewals::RENEWAL) === '1' || $order->get_meta(self::STARTED) !== '' || $order->get_customer_id() < 1) {
            return null;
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

        return null;
    }

    /** @param array<array-key, mixed> $line */
    private static function planOf(array $line): ?Plan
    {
        $id = self::planId($line);

        return $id === null ? null : Plans::get($id);
    }

    /** The plan a cart line is on, 0 for none; null when it doesn't say. */
    private static function planId(mixed $line): ?int
    {
        $id = is_array($line) ? ($line[self::FIELD] ?? null) : null;

        return is_int($id) ? $id : null;
    }
}
