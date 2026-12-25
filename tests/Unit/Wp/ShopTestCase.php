<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooSellingPlans\Tests\Unit\Wp;

use PHPUnit\Framework\TestCase;

/** A shop with an empty cart before each test. The same in every companion plugin, but for its namespace and helpers it has no use for. */
abstract class ShopTestCase extends TestCase
{
    protected function setUp(): void
    {
        $_POST = $_REQUEST = $_GET = [];
        wp_set_current_user(0);
        self::cart()->empty_cart();
        self::session()->set('order_awaiting_payment', null);
        self::session()->set('store_api_draft_order', null);
        wc_clear_notices();
    }

    protected static function product(string $name, string $price, ?int $stock = null): int
    {
        $product = new \WC_Product_Simple();
        $product->set_name($name);
        $product->set_regular_price($price);
        if ($stock !== null) {
            $product->set_manage_stock(true);
            $product->set_stock_quantity($stock);
        }

        return $product->save();
    }

    protected static function read(int $id): \WC_Product
    {
        $product = wc_get_product($id);
        self::assertInstanceOf(\WC_Product::class, $product);

        return $product;
    }

    /**
     * What the product page's form does.
     *
     * @param array<string, mixed> $form
     */
    protected static function add(int $id, int $quantity = 1, array $form = []): bool
    {
        $_REQUEST = $_POST = $form;
        $added = apply_filters('woocommerce_add_to_cart_validation', true, $id, $quantity) === true && self::cart()->add_to_cart($id, $quantity) !== false;
        $_REQUEST = $_POST = [];

        return $added;
    }

    /** @return list<array{string, int, float}> each line's product, quantity and total */
    protected static function lines(): array
    {
        self::cart()->calculate_totals();
        $lines = [];
        foreach (self::cart()->get_cart() as $line) {
            self::assertIsArray($line);
            $product = $line['data'] ?? null;
            self::assertInstanceOf(\WC_Product::class, $product);
            $quantity = $line['quantity'] ?? null;
            $total = $line['line_total'] ?? null;
            $lines[] = [$product->get_name(), is_numeric($quantity) ? (int) $quantity : 0, is_numeric($total) ? round((float) $total, 2) : 0.0];
        }

        return $lines;
    }

    /** The classic checkout, up to the payment: the order, or what the buyer is told instead. */
    protected static function order(string $email = 'alex@example.com'): \WC_Order|string
    {
        self::cart()->calculate_totals();
        do_action('woocommerce_check_cart_items');
        $said = self::said();
        if ($said !== '') {
            return $said;
        }
        $id = \WC_Checkout::instance()->create_order(['billing_email' => $email, 'payment_method' => 'bacs']);
        if ($id instanceof \WP_Error) {
            return $id->get_error_message();
        }

        return self::reread($id);
    }

    protected static function placed(string $email = 'alex@example.com'): \WC_Order
    {
        $order = self::order($email);
        self::assertInstanceOf(\WC_Order::class, $order, is_string($order) ? $order : '');

        return $order;
    }

    protected static function reread(int $id): \WC_Order
    {
        $order = wc_get_order($id);
        self::assertInstanceOf(\WC_Order::class, $order);

        return $order;
    }

    /** What WooCommerce tells the visitor. */
    protected static function said(): string
    {
        $said = '';
        foreach (wc_get_notices('error') as $notice) {
            $text = $notice['notice'] ?? '';
            $said .= is_string($text) ? html_entity_decode($text) . "\n" : '';
        }
        wc_clear_notices();

        return $said;
    }

    protected static function cart(): \WC_Cart
    {
        $cart = WC()->cart;
        self::assertInstanceOf(\WC_Cart::class, $cart);

        return $cart;
    }

    protected static function session(): \WC_Session
    {
        $session = WC()->session;
        self::assertInstanceOf(\WC_Session::class, $session);

        return $session;
    }
}
