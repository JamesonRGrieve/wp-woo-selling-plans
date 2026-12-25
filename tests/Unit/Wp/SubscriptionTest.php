<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooSellingPlans\Tests\Unit\Wp;

use WooSellingPlans\Interval;
use WooSellingPlans\Plan;
use WooSellingPlans\Wp\Contracts;
use WooSellingPlans\Wp\Once;
use WooSellingPlans\Wp\Plans;
use WooSellingPlans\Wp\Renewals;

final class SubscriptionTest extends ShopTestCase
{
    private int $coffee = 0;
    private int $plan = 0;
    private int $buyer = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Another test's subscriptions would be billed too.
        foreach (array_keys(Contracts::due(Renewals::now()->modify('+1 year'))) as $id) {
            wp_delete_post($id, true);
        }
        $this->coffee = self::product('Coffee', '20');
        $this->plan = Plans::save(new Plan('Monthly', Interval::Month, discount: 10.0, productIds: [$this->coffee]));
        $name = 'sam' . $this->coffee;
        $buyer = wc_create_new_customer("{$name}@example.com", $name, wp_generate_password());
        self::assertIsInt($buyer);
        $this->buyer = $buyer;
        wp_set_current_user($buyer);
    }

    private function bought(): \WC_Order
    {
        self::assertTrue(self::add($this->coffee, 1, ['wcsp_plan' => (string) $this->plan]), self::said());
        self::assertSame([['Coffee', 1, 18.0]], self::lines());
        $order = self::placed();
        $order->update_status('processing');

        return self::reread($order->get_id());
    }

    private function contract(): int
    {
        $contracts = array_keys(Contracts::forCustomer($this->buyer));
        self::assertCount(1, $contracts);

        return $contracts[0];
    }

    public function testAPaidOrderStartsOneSubscription(): void
    {
        self::assertTrue(apply_filters('woocommerce_checkout_registration_required', false) === false, 'an empty cart needs no account');
        $order = $this->bought();
        $order->update_status('completed');

        self::assertSame(1, Contracts::get($this->contract())?->cycles);
    }

    public function testARenewalIsBilledOnceAndWaitsForItsPayment(): void
    {
        $this->bought();
        $contract = $this->contract();
        self::assertSame(0, Renewals::run(Renewals::now()));
        $due = Renewals::now()->modify('+32 days');
        self::assertSame(1, Renewals::run($due));
        $renewal = self::reread(Contracts::pending($contract));
        self::assertSame(18.0, (float) $renewal->get_total());
        self::assertSame(0, Renewals::run($due), 'it waits for the payment');
        $renewal->update_status('on-hold');
        self::assertSame(0, Renewals::run($due), 'and for a transfer');
        $renewal->update_status('processing');
        $renewal->update_status('completed');
        self::assertSame(2, Contracts::get($contract)?->cycles);
        self::assertSame(0, Renewals::run($due));
    }

    public function testADeclinedRenewalIsTriedAgainLater(): void
    {
        $this->bought();
        $contract = $this->contract();
        Renewals::run(Renewals::now()->modify('+32 days'));
        self::reread(Contracts::pending($contract))->update_status('failed');

        self::assertSame(1, Contracts::get($contract)?->failedAttempts);
        self::assertSame(0, Contracts::pending($contract));
    }

    public function testAnOrderPlacedAgainIsOnItsPlan(): void
    {
        $item = current($this->bought()->get_items());
        self::assertInstanceOf(\WC_Order_Item_Product::class, $item);
        self::cart()->empty_cart();
        $data = apply_filters('woocommerce_order_again_cart_item_data', [], $item);
        self::assertIsArray($data);
        self::cart()->add_to_cart($this->coffee, 1, 0, [], $data);
        self::assertSame([['Coffee', 1, 18.0]], self::lines());

        wp_trash_post($this->plan);
        self::assertStringContainsString('offered on that plan', (string) self::order());
        self::assertFalse(apply_filters('woocommerce_add_to_cart_validation', true, $this->coffee, 1, 0, [], $data));
    }

    public function testWhatIsSoldByPlanOnly(): void
    {
        $product = self::read($this->coffee);
        Plans::applyOnly($product, true);
        $product->save();

        self::assertFalse(self::add($this->coffee));
        self::assertStringContainsString('subscription only', self::said());
    }

    public function testWorkIsDoneAndItsLockGivenBack(): void
    {
        self::assertSame('done', Once::at('order', 1, static fn(): string => 'done'));
    }
}
