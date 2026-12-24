<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooSellingPlans\Wp;

use InvalidArgumentException;
use WC_Product;
use WooSellingPlans\Contract;
use WooSellingPlans\ContractStatus;

/**
 * My Account → Subscriptions: each of the customer's contracts with what it renews, its next billing and total,
 * and buttons to pause, resume, skip the next billing or cancel. Changes are posted with a nonce and only to the
 * customer's own contracts, except those the shop holds.
 */
final class Account
{
    public const ENDPOINT = 'subscriptions';
    private const NONCE = 'wcsp_account';
    private const DOMAIN = 'wp-woo-selling-plans';

    public static function register(): void
    {
        add_action('init', static fn() => add_rewrite_endpoint(self::ENDPOINT, EP_ROOT | EP_PAGES));
        add_filter('woocommerce_get_query_vars', self::queryVars(...));
        add_filter('woocommerce_account_menu_items', self::menu(...));
        add_action('woocommerce_account_' . self::ENDPOINT . '_endpoint', self::page(...));
        add_action('template_redirect', self::act(...));
    }

    /** @return array<array-key, mixed>|mixed */
    public static function queryVars(mixed $vars): mixed
    {
        if (is_array($vars)) {
            $vars[self::ENDPOINT] = self::ENDPOINT;
        }

        return $vars;
    }

    /** @return array<array-key, mixed>|mixed */
    public static function menu(mixed $items): mixed
    {
        if (!is_array($items)) {
            return $items;
        }
        $menu = [];
        foreach ($items as $key => $label) {
            if ($key === 'customer-logout') {
                $menu[self::ENDPOINT] = __('Subscriptions', self::DOMAIN);
            }
            $menu[(string) $key] = $label;
        }

        return $menu;
    }

    public static function page(): void
    {
        $contracts = Contracts::forCustomer(get_current_user_id());
        if ($contracts === []) {
            echo '<p>' . esc_html__('You have no subscriptions.', self::DOMAIN) . '</p>';

            return;
        }
        echo '<table class="woocommerce-orders-table shop_table shop_table_responsive"><thead><tr>'
            . '<th>' . esc_html__('Subscription', self::DOMAIN) . '</th><th>' . esc_html__('Status', self::DOMAIN) . '</th>'
            . '<th>' . esc_html__('Next billing', self::DOMAIN) . '</th><th>' . esc_html__('Total', self::DOMAIN) . '</th>'
            . '<th><span class="screen-reader-text">' . esc_html__('Actions', self::DOMAIN) . '</span></th></tr></thead><tbody>';
        foreach ($contracts as $id => $contract) {
            echo '<tr><td data-title="' . esc_attr__('Subscription', self::DOMAIN) . '">#' . esc_html((string) $id) . '<br>' . esc_html(self::items($contract)) . '</td>'
                . '<td data-title="' . esc_attr__('Status', self::DOMAIN) . '">' . esc_html(self::label($contract)) . '</td>'
                . '<td data-title="' . esc_attr__('Next billing', self::DOMAIN) . '">' . esc_html($contract->status->open() && !$contract->held ? self::date($contract->nextBillingAt) : '—') . '</td>'
                . '<td data-title="' . esc_attr__('Total', self::DOMAIN) . '">' . wp_kses_post(wc_price($contract->total(), ['currency' => $contract->currency])) . '</td>'
                . '<td>' . self::buttons($id, $contract) . '</td></tr>';
        }
        echo '</tbody></table>';
    }

    /** Applies a customer's pause, resume, skip or cancel, then returns to the page. */
    public static function act(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified just below.
        $action = isset($_POST['wcsp_action']) && is_string($_POST['wcsp_action']) ? sanitize_key($_POST['wcsp_action']) : '';
        $id = isset($_POST['wcsp_contract']) && is_numeric($_POST['wcsp_contract']) ? (int) $_POST['wcsp_contract'] : 0;
        $nonce = isset($_POST['_wcsp_nonce']) && is_string($_POST['_wcsp_nonce']) ? sanitize_key($_POST['_wcsp_nonce']) : '';
        // phpcs:enable
        if ($action === '' || $id < 1 || !is_user_logged_in() || wp_verify_nonce($nonce, self::NONCE . $id) === false) {
            return;
        }
        $contract = Contracts::get($id);
        if ($contract === null || $contract->customerId !== get_current_user_id() || $contract->held) {
            return;
        }
        try {
            $changed = $action === 'hold' ? throw new InvalidArgumentException('Only the shop holds a subscription.') : self::apply($contract, $action);
            Contracts::save($changed, $id);
            wc_add_notice(__('Your subscription is updated.', self::DOMAIN));
        } catch (InvalidArgumentException) {
            wc_add_notice(__('That change can\'t be made to this subscription.', self::DOMAIN), 'error');
        }
        wp_safe_redirect(wc_get_account_endpoint_url(self::ENDPOINT));
        exit;
    }

    /** @throws InvalidArgumentException when the change doesn't apply */
    public static function apply(Contract $contract, string $action): Contract
    {
        $now = Renewals::now();

        return match ($action) {
            'pause' => $contract->pause(),
            'hold' => $contract->hold(),
            'resume' => $contract->resume($now),
            'skip' => $contract->skip(),
            'cancel' => $contract->cancel($now),
            default => throw new InvalidArgumentException('Unknown change.'),
        };
    }

    public static function status(ContractStatus $status): string
    {
        return match ($status) {
            ContractStatus::Active => __('Active', self::DOMAIN),
            ContractStatus::Paused => __('Paused', self::DOMAIN),
            ContractStatus::PastDue => __('Payment due', self::DOMAIN),
            ContractStatus::Cancelled => __('Cancelled', self::DOMAIN),
            ContractStatus::Expired => __('Ended', self::DOMAIN),
        };
    }

    /** The status, or that the shop holds it. */
    public static function label(Contract $contract): string
    {
        return $contract->held ? __('On hold by the shop', self::DOMAIN) : self::status($contract->status);
    }

    public static function items(Contract $contract): string
    {
        $names = [];
        foreach ($contract->lines as $line) {
            $product = wc_get_product($line->productId);
            $names[] = ($product instanceof WC_Product ? $product->get_name() : '#' . $line->productId) . ' × ' . $line->quantity;
        }

        return implode(', ', $names);
    }

    public static function date(\DateTimeImmutable $time): string
    {
        $format = get_option('date_format');

        return (string) wp_date(is_string($format) && $format !== '' ? $format : 'Y-m-d', $time->getTimestamp());
    }

    private static function buttons(int $id, Contract $contract): string
    {
        if ($contract->held) {
            return esc_html__('The shop will start this subscription here. Contact the shop to change it.', self::DOMAIN);
        }
        $actions = match ($contract->status) {
            ContractStatus::Active => ['skip' => __('Skip next', self::DOMAIN), 'pause' => __('Pause', self::DOMAIN), 'cancel' => __('Cancel', self::DOMAIN)],
            ContractStatus::PastDue => ['pause' => __('Pause', self::DOMAIN), 'cancel' => __('Cancel', self::DOMAIN)],
            ContractStatus::Paused => ['resume' => __('Resume', self::DOMAIN), 'cancel' => __('Cancel', self::DOMAIN)],
            default => [],
        };
        $html = '';
        foreach ($actions as $action => $label) {
            $html .= '<form method="post" style="display:inline-block;margin:0 .25em .25em 0">'
                . wp_nonce_field(self::NONCE . $id, '_wcsp_nonce', false, false)
                . '<input type="hidden" name="wcsp_contract" value="' . esc_attr((string) $id) . '">'
                . '<button type="submit" class="woocommerce-button button" name="wcsp_action" value="' . esc_attr($action) . '"'
                . ($action === 'cancel' ? ' onclick="return confirm(' . esc_attr((string) wp_json_encode(__('Cancel this subscription?', self::DOMAIN))) . ')"' : '')
                . '>' . esc_html($label) . '</button></form>';
        }

        return $html;
    }
}
