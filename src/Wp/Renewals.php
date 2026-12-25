<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooSellingPlans\Wp;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use WC_Customer;
use WC_Order;
use WC_Product;
use WooSellingPlans\Contract;

/**
 * The renewal scheduler. Every hour (WP-Cron) each contract with a billing due gets a renewal order at its
 * contract prices, then a charge is attempted through the `wp_woo_selling_plans_charge` filter: a payment
 * integration (Square card on file, issue #2) returns true when it charged the stored card, false when the card
 * was declined. With no integration the order waits for the customer, who is emailed the invoice to pay. A paid
 * renewal moves the contract on; a declined one makes it past due and retries, then cancels it.
 *
 * ```php
 * add_filter('wp_woo_selling_plans_charge', fn(?bool $paid, WC_Order $order, Contract $contract): ?bool => $myGateway->charge($order, $contract->paymentToken), 10, 3);
 * ```
 */
final class Renewals
{
    public const HOOK = 'wcsp_renewals';
    /** Order meta: the contract an order started or renews. */
    public const CONTRACT = '_wcsp_contract';
    /** Order meta: '1' on a renewal order. */
    public const RENEWAL = '_wcsp_renewal';
    /** Order meta: '1' once its payment moved the contract on. */
    public const COUNTED = '_wcsp_counted';
    private const DOMAIN = 'wp-woo-selling-plans';

    public static function register(string $pluginFile): void
    {
        add_action(self::HOOK, static function (): void {
            self::run(self::now());
        });
        add_action('init', static function (): void {
            if (wp_next_scheduled(self::HOOK) === false) {
                wp_schedule_event(time(), 'hourly', self::HOOK);
            }
        });
        register_deactivation_hook($pluginFile, static function (): void {
            wp_clear_scheduled_hook(self::HOOK);
        });
        add_action('woocommerce_order_status_processing', self::paid(...));
        add_action('woocommerce_order_status_completed', self::paid(...));
        add_action('woocommerce_order_status_failed', self::declined(...));
    }

    public static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /** Bills every contract due by `$now`; returns how many renewal orders it created. */
    public static function run(DateTimeImmutable $now): int
    {
        $created = 0;
        foreach (array_keys(Contracts::due($now)) as $id) {
            try {
                if (Once::at('contract', $id, static fn(): ?WC_Order => self::renewDue($id, $now)) !== null) {
                    ++$created;
                }
            } catch (Throwable $e) {
                wc_get_logger()->error(sprintf('Subscription #%d: the renewal failed: %s', $id, $e->getMessage()), ['source' => 'wp-woo-selling-plans']);
            }
        }

        return $created;
    }

    /** The contract as it is now: another run may have billed it since the list was read. */
    private static function renewDue(int $id, DateTimeImmutable $now): ?WC_Order
    {
        wp_cache_delete($id, 'post_meta');
        $contract = Contracts::get($id);

        return $contract !== null && $contract->due($now) ? self::renew($id, $contract, $now) : null;
    }

    /**
     * Creates the contract's renewal order (unless one already waits for payment) and tries to charge it.
     * Returns the order created, or null.
     */
    public static function renew(int $id, Contract $contract, DateTimeImmutable $now): ?WC_Order
    {
        $waiting = wc_get_order(Contracts::pending($id));
        // One on hold waits too: for a bank transfer, or a payment the shop has to confirm.
        if ($waiting instanceof WC_Order && ($waiting->needs_payment() || $waiting->has_status('on-hold'))) {
            return null;
        }
        $order = wc_create_order(['customer_id' => $contract->customerId, 'created_via' => 'wp-woo-selling-plans']);
        if (!$order instanceof WC_Order) {
            return null;
        }
        foreach ($contract->lines as $line) {
            $product = wc_get_product($line->productId);
            if ($product instanceof WC_Product) {
                $total = (string) round($line->unitPrice * $line->quantity, wc_get_price_decimals());
                $order->add_product($product, $line->quantity, ['subtotal' => $total, 'total' => $total]);
            }
        }
        $customer = new WC_Customer($contract->customerId);
        $order->set_address($customer->get_billing(), 'billing');
        $order->set_address($customer->get_shipping(), 'shipping');
        if ($contract->currency !== '') {
            $order->set_currency($contract->currency);
        }
        if ($contract->paymentMethod !== '') {
            $order->set_payment_method($contract->paymentMethod);
        }
        $order->update_meta_data(self::CONTRACT, (string) $id);
        $order->update_meta_data(self::RENEWAL, '1');
        $order->calculate_totals();
        $order->add_order_note(sprintf(
            /* translators: %d: subscription number */
            __('Renewal of subscription #%d.', self::DOMAIN),
            $id,
        ));
        $order->save();
        Contracts::setPending($id, $order->get_id());

        /** @var bool|null $paid */
        $paid = apply_filters('wp_woo_selling_plans_charge', null, $order, $contract);
        if ($paid === true) {
            $order->payment_complete();
        } elseif ($paid === false) {
            $order->update_status('failed', __('The renewal charge was declined.', self::DOMAIN));
        } else {
            $email = WC()->mailer()->get_emails()['WC_Email_Customer_Invoice'] ?? null;
            if (is_object($email) && method_exists($email, 'trigger')) {
                $email->trigger($order->get_id(), $order);
            }
        }

        return $order;
    }

    /** A paid order: a renewal moves its contract on (once). */
    public static function paid(mixed $orderId): void
    {
        if (is_numeric($orderId) && (int) $orderId > 0) {
            Once::at('order', (int) $orderId, static fn(): null => self::moveOn((int) $orderId), 10);
        }
    }

    private static function moveOn(int $orderId): null
    {
        $order = wc_get_order($orderId);
        if (!$order instanceof WC_Order) {
            return null;
        }
        $order->read_meta_data(true);
        $id = $order->get_meta(self::RENEWAL) !== '1' || $order->get_meta(self::COUNTED) === '1' ? 0 : self::contractOf($order);
        wp_cache_delete($id, 'post_meta');
        $contract = $id === 0 ? null : Contracts::get($id);
        if ($contract === null || !$contract->status->open()) {
            return null;
        }
        Contracts::save($contract->renewed(self::now()), $id);
        Contracts::setPending($id, 0);
        $order->update_meta_data(self::COUNTED, '1');
        $order->save();

        return null;
    }

    /** A declined renewal: its contract is past due (retried in two days), or cancelled after three. */
    public static function declined(mixed $orderId): void
    {
        $order = is_numeric($orderId) ? wc_get_order((int) $orderId) : null;
        if (!$order instanceof WC_Order || $order->get_meta(self::RENEWAL) !== '1' || $order->get_meta(self::COUNTED) === '1') {
            return;
        }
        $id = self::contractOf($order);
        $contract = $id === 0 ? null : Contracts::get($id);
        if ($contract === null || !$contract->status->open() || Contracts::pending($id) !== $order->get_id()) {
            return;
        }
        Contracts::save($contract->failed(self::now()), $id);
        Contracts::setPending($id, 0);
    }

    public static function contractOf(WC_Order $order): int
    {
        $id = $order->get_meta(self::CONTRACT);

        return is_numeric($id) ? (int) $id : 0;
    }
}
