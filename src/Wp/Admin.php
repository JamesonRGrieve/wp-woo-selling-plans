<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooSellingPlans\Wp;

use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use WC_Product;
use WooSellingPlans\Contract;
use WooSellingPlans\Interval;
use WooSellingPlans\Plan;
use WP_Post;

/**
 * The admin under WooCommerce: Selling plans (name, schedule, trial, price, cycles, the products offered on it)
 * and Subscriptions (a list with customer, status, next billing and total; each contract's lines, and its
 * pause, resume, skip, cancel and next billing date). Saving a plan that can't be sold keeps the old one and says
 * why.
 */
final class Admin
{
    private const NONCE = 'wcsp_admin';
    private const NOTICE = 'wcsp_admin_notice_';
    private const DOMAIN = 'wp-woo-selling-plans';

    public static function register(): void
    {
        add_action('add_meta_boxes_' . Plans::POST_TYPE, static fn() => add_meta_box('wcsp-plan', __('Plan', self::DOMAIN), self::planBox(...), null, 'normal', 'high'));
        add_action('save_post_' . Plans::POST_TYPE, self::savePlan(...), 10, 2);
        add_action('add_meta_boxes_' . Contracts::POST_TYPE, static fn() => add_meta_box('wcsp-contract', __('Subscription', self::DOMAIN), self::contractBox(...), null, 'normal', 'high'));
        add_action('save_post_' . Contracts::POST_TYPE, self::saveContract(...), 10, 2);
        add_filter('manage_' . Contracts::POST_TYPE . '_posts_columns', self::columns(...));
        add_action('manage_' . Contracts::POST_TYPE . '_posts_custom_column', self::column(...), 10, 2);
        add_action('admin_notices', self::notice(...));
        add_action('woocommerce_product_options_general_product_data', self::onlyField(...));
        add_action('woocommerce_admin_process_product_object', self::saveOnly(...));
    }

    /** On a product's General tab: whether it is sold on a plan only. */
    public static function onlyField(): void
    {
        global $product_object;
        if ($product_object instanceof WC_Product) {
            woocommerce_wp_checkbox([
                'id' => Plans::ONLY,
                'label' => __('Subscription only', self::DOMAIN),
                'description' => __('Sold on a selling plan, not as a one-time purchase', self::DOMAIN),
                'value' => $product_object->get_meta(Plans::ONLY, true, 'edit') === '1' ? 'yes' : 'no',
            ]);
        }
    }

    /** WooCommerce checked the product form's nonce and the user's right to edit it before this. */
    public static function saveOnly(mixed $product): void
    {
        if ($product instanceof WC_Product) {
            // phpcs:ignore WordPress.Security.NonceVerification
            Plans::applyOnly($product, isset($_POST[Plans::ONLY]));
        }
    }

    public static function planBox(WP_Post $post): void
    {
        $plan = Plan::fromJson(get_post_meta($post->ID, Plans::DATA, true)) ?? new Plan('-', Interval::Month);
        wp_nonce_field(self::NONCE, '_wcsp_nonce');
        echo '<table class="form-table"><tbody>';
        $intervals = '';
        foreach ([Interval::Day->value => __('days', self::DOMAIN), Interval::Week->value => __('weeks', self::DOMAIN), Interval::Month->value => __('months', self::DOMAIN), Interval::Year->value => __('years', self::DOMAIN)] as $value => $label) {
            $intervals .= '<option value="' . esc_attr($value) . '"' . selected($plan->interval->value, $value, false) . '>' . esc_html($label) . '</option>';
        }
        self::row('wcsp-count', __('Bills every', self::DOMAIN), '<input id="wcsp-count" type="number" min="1" max="365" name="wcsp[count]" value="' . esc_attr((string) $plan->count) . '" style="width:6em"> <select name="wcsp[interval]" aria-label="' . esc_attr__('Interval', self::DOMAIN) . '">' . $intervals . '</select>');
        self::row('wcsp-trial', __('Free trial (days)', self::DOMAIN), '<input id="wcsp-trial" type="number" min="0" max="730" name="wcsp[trial]" value="' . esc_attr((string) $plan->trialDays) . '" style="width:6em">');
        self::row('wcsp-discount', __('Discount (%)', self::DOMAIN), '<input id="wcsp-discount" type="number" min="0" max="99.99" step="0.01" name="wcsp[discount]" value="' . esc_attr((string) $plan->discount) . '" style="width:6em">');
        self::row('wcsp-fixed', __('Or a fixed price per unit', self::DOMAIN), '<input id="wcsp-fixed" type="number" min="0" step="0.01" name="wcsp[fixed]" value="' . esc_attr($plan->fixedPrice === null ? '' : (string) $plan->fixedPrice) . '" style="width:8em">');
        self::row('wcsp-cycles', __('Billings (empty: until cancelled)', self::DOMAIN), '<input id="wcsp-cycles" type="number" min="1" name="wcsp[cycles]" value="' . esc_attr($plan->maxCycles === null ? '' : (string) $plan->maxCycles) . '" style="width:6em">');
        $products = '';
        foreach ($plan->productIds as $id) {
            $product = wc_get_product($id);
            if ($product instanceof WC_Product) {
                $products .= '<option value="' . esc_attr((string) $id) . '" selected>' . esc_html(wp_strip_all_tags($product->get_formatted_name())) . '</option>';
            }
        }
        self::row('wcsp-products', __('Offered on', self::DOMAIN), '<select id="wcsp-products" multiple class="wc-product-search" style="min-width:20em" name="wcsp[products][]" data-action="woocommerce_json_search_products_and_variations" data-placeholder="' . esc_attr__('Products', self::DOMAIN) . '">' . $products . '</select>');
        self::row('wcsp-enabled', __('Offered', self::DOMAIN), '<label><input id="wcsp-enabled" type="checkbox" name="wcsp[enabled]" value="1"' . checked($plan->enabled, true, false) . '> ' . esc_html__('Shown on its products', self::DOMAIN) . '</label>');
        if ($plan->externalId !== null) {
            self::row('', __('Mirrored from', self::DOMAIN), '<code>' . esc_html($plan->externalId) . '</code>');
        }
        echo '</tbody></table>';
    }

    public static function savePlan(mixed $id, mixed $post): void
    {
        $form = self::form($id, $post);
        if ($form === null || !is_int($id) || !$post instanceof WP_Post) {
            return;
        }
        $number = static fn(string $key): ?float => is_numeric($form[$key] ?? null) ? (float) $form[$key] : null;
        $products = is_array($form['products'] ?? null) ? array_values(array_filter(array_map(static fn(mixed $v): int => is_numeric($v) ? (int) $v : 0, $form['products']))) : [];
        $current = Plans::get($id);
        try {
            $plan = new Plan(
                $post->post_title === '' ? __('Selling plan', self::DOMAIN) : $post->post_title,
                Interval::tryFrom(is_string($form['interval'] ?? null) ? $form['interval'] : '') ?? Interval::Month,
                (int) ($number('count') ?? 1),
                (int) ($number('trial') ?? 0),
                $number('discount') ?? 0.0,
                $number('fixed'),
                $number('cycles') === null ? null : (int) $number('cycles'),
                $products,
                ($form['enabled'] ?? '') === '1',
                $current?->externalId,
            );
            remove_action('save_post_' . Plans::POST_TYPE, self::savePlan(...));
            Plans::save($plan, $id);
        } catch (InvalidArgumentException $e) {
            set_transient(self::NOTICE . get_current_user_id(), $e->getMessage(), 60);
        }
    }

    public static function contractBox(WP_Post $post): void
    {
        $contract = Contracts::get($post->ID);
        if ($contract === null) {
            echo '<p>' . esc_html__('This subscription can\'t be read.', self::DOMAIN) . '</p>';

            return;
        }
        wp_nonce_field(self::NONCE, '_wcsp_nonce');
        $user = get_userdata($contract->customerId);
        echo '<table class="form-table"><tbody>';
        self::row('', __('Customer', self::DOMAIN), $user === false ? '#' . esc_html((string) $contract->customerId) : '<a href="' . esc_url(get_edit_user_link($contract->customerId)) . '">' . esc_html($user->display_name) . '</a>');
        self::row('', __('Renews', self::DOMAIN), esc_html(Account::items($contract)) . ' — ' . wp_kses_post(wc_price($contract->total(), ['currency' => $contract->currency])));
        $plan = $contract->planId > 0 ? get_the_title($contract->planId) : '';
        self::row('', __('Plan', self::DOMAIN), esc_html($plan === '' ? '—' : $plan) . ' (' . esc_html(sprintf(
            /* translators: 1: count, 2: interval unit (day, week, month, year) */
            __('every %1$d %2$s', self::DOMAIN),
            $contract->count,
            $contract->interval->value,
        )) . ')');
        self::row('', __('Status', self::DOMAIN), esc_html(Account::label($contract)) . ' — ' . esc_html(sprintf(
            /* translators: 1: billings paid, 2: failed attempts */
            __('%1$d billings paid, %2$d failed attempts', self::DOMAIN),
            $contract->cycles,
            $contract->failedAttempts,
        )));
        if ($contract->status->open()) {
            $local = $contract->nextBillingAt->setTimezone(wp_timezone())->format('Y-m-d\TH:i');
            self::row('wcsp-next', __('Next billing', self::DOMAIN), '<input id="wcsp-next" type="datetime-local" name="wcsp[next]" value="' . esc_attr($local) . '">');
            $actions = '<option value="">' . esc_html__('No change', self::DOMAIN) . '</option>';
            foreach (['pause' => __('Pause', self::DOMAIN), 'hold' => __('Hold (only the shop can resume it)', self::DOMAIN), 'resume' => __('Resume', self::DOMAIN), 'skip' => __('Skip the next billing', self::DOMAIN), 'cancel' => __('Cancel', self::DOMAIN)] as $value => $label) {
                $actions .= '<option value="' . esc_attr($value) . '">' . esc_html($label) . '</option>';
            }
            self::row('wcsp-action', __('Change', self::DOMAIN), '<select id="wcsp-action" name="wcsp[action]">' . $actions . '</select>');
        }
        $pending = Contracts::pending($post->ID);
        if ($pending > 0) {
            self::row('', __('Renewal waiting for payment', self::DOMAIN), '<a href="' . esc_url((string) get_edit_post_link($pending)) . '">#' . esc_html((string) $pending) . '</a>');
        }
        if ($contract->externalId !== null) {
            self::row('', __('Mirrored from', self::DOMAIN), '<code>' . esc_html($contract->externalId) . '</code>');
        }
        echo '</tbody></table>';
    }

    public static function saveContract(mixed $id, mixed $post): void
    {
        if (!is_int($id)) {
            return;
        }
        $form = self::form($id, $post);
        $contract = Contracts::get($id);
        if ($form === null || $contract === null || !$contract->status->open()) {
            return;
        }
        try {
            $next = is_string($form['next'] ?? null) && $form['next'] !== '' ? new DateTimeImmutable($form['next'], wp_timezone()) : null;
            if ($next !== null && Contract::time($next) !== Contract::time($contract->nextBillingAt)) {
                $contract = $contract->with(nextBillingAt: $next->setTimezone(new \DateTimeZone('UTC')));
            }
            $action = is_string($form['action'] ?? null) ? $form['action'] : '';
            if ($action !== '') {
                $contract = Account::apply($contract, $action);
            }
            remove_action('save_post_' . Contracts::POST_TYPE, self::saveContract(...));
            Contracts::save($contract, $id);
        } catch (Exception $e) {
            set_transient(self::NOTICE . get_current_user_id(), $e->getMessage(), 60);
        }
    }

    /**
     * @param array<array-key, mixed> $columns
     * @return array<array-key, mixed>
     */
    public static function columns(array $columns): array
    {
        return [
            'cb' => $columns['cb'] ?? '',
            'title' => __('Subscription', self::DOMAIN),
            'wcsp_customer' => __('Customer', self::DOMAIN),
            'wcsp_status' => __('Status', self::DOMAIN),
            'wcsp_next' => __('Next billing', self::DOMAIN),
            'wcsp_total' => __('Total', self::DOMAIN),
        ];
    }

    public static function column(mixed $column, mixed $id): void
    {
        $contract = is_int($id) ? Contracts::get($id) : null;
        if ($contract === null) {
            return;
        }
        $user = get_userdata($contract->customerId);
        echo match ($column) {
            'wcsp_customer' => esc_html($user === false ? '#' . $contract->customerId : $user->display_name),
            'wcsp_status' => esc_html(Account::label($contract)),
            'wcsp_next' => esc_html($contract->status->open() ? Account::date($contract->nextBillingAt) : '—'),
            'wcsp_total' => wp_kses_post(wc_price($contract->total(), ['currency' => $contract->currency])),
            default => '',
        };
    }

    public static function notice(): void
    {
        $key = self::NOTICE . get_current_user_id();
        $message = get_transient($key);
        if (is_string($message) && $message !== '') {
            delete_transient($key);
            echo '<div class="notice notice-error"><p>' . esc_html(sprintf(
                /* translators: %s: what is wrong */
                __('Not saved: %s', self::DOMAIN),
                $message,
            )) . '</p></div>';
        }
    }

    /** @return array<array-key, mixed>|null the posted fields, when the request may save this post */
    private static function form(mixed $id, mixed $post): ?array
    {
        if (!is_int($id) || !$post instanceof WP_Post || !isset($_POST['_wcsp_nonce']) || !is_string($_POST['_wcsp_nonce'])
            || wp_verify_nonce(sanitize_key($_POST['_wcsp_nonce']), self::NONCE) === false || !current_user_can('edit_post', $id)
            || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)) {
            return null;
        }
        $form = isset($_POST['wcsp']) && is_array($_POST['wcsp']) ? wp_unslash($_POST['wcsp']) : [];

        return array_map(static fn(mixed $value): mixed => is_string($value) ? sanitize_text_field($value) : $value, $form);
    }

    private static function row(string $for, string $label, string $field): void
    {
        echo '<tr><th scope="row">' . ($for === '' ? esc_html($label) : '<label for="' . esc_attr($for) . '">' . esc_html($label) . '</label>') . '</th><td>' . $field . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- fields are escaped where built.
    }
}
