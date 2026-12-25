# wp-woo-selling-plans

Subscriptions and selling plans for WooCommerce: renewal orders on schedule, charged by a payment integration or
paid from an emailed invoice. Charging a saved Square card is not built yet ([issue #2](https://git.zephyrex.dev/JamesonRGrieve/wp-woo-selling-plans/issues/2)).

A companion to [wp-woo-idempotent-importer](https://github.com/JamesonRGrieve/wp-woo-idempotent-importer):
the importer mirrors stores from Shopify, BigCommerce, Squarespace, Wix, Magento, Lightspeed, Ecwid, Etsy and
Square into WooCommerce, and must enforce everything the source store enforced. Where WooCommerce can't hold
a concern natively, a companion plugin like this one holds it, one plugin per concern.

## What it does

- **Plans.** WooCommerce → Selling plans: a name, how often it bills (every *n* days, weeks, months or years), an
  optional free trial, a discount or a fixed price per unit, an optional number of billings, and the products
  (or their variations) it is offered on.
- **Buying on a plan.** Those products show "One-time purchase" and each plan. A line on a plan costs the plan's
  price, or nothing during a trial, and checkout requires an account. Once the order is paid, one contract
  starts per plan with that order's lines on it.
- **Subscription only.** A product (General tab) or variation (through the API) can be sold on a plan only: its page offers
  no one-time purchase, and adding it to the cart or checking out without a plan is refused.
- **Variations.** A plan can be offered on single variations; the product page shows the plans of the chosen variation, at
  its price.
- **Contracts.** WooCommerce → Subscriptions lists each contract's customer, status, next billing and total.
  A contract keeps its own copy of the schedule, so editing a plan doesn't move existing contracts. Monthly and
  yearly billing keeps the day it started on: a contract started on 31 January bills on 28 February, then 31 March.
- **Renewals.** Every hour (WP-Cron), each contract due gets a renewal order at its contract prices. A payment
  integration charges it through the `wp_woo_selling_plans_charge` filter: true marks the order paid and moves the
  contract on, false fails it. A failed renewal makes the contract past due, retries two days later, and cancels it
  after three failures. With no integration, the customer is emailed the invoice to pay. Square card-on-file
  charging is [issue #2](https://git.zephyrex.dev/JamesonRGrieve/wp-woo-selling-plans/issues/2).
- **Pause, skip and cancel.** In My Account → Subscriptions the customer can skip the next billing, pause (billings
  missed while paused are skipped when it resumes), resume or cancel. In the admin, the shop can make the same
  changes and move the next billing date.
- **Hold.** The shop can hold a subscription: it is paused, and only the shop can resume it. The customer sees that it is
  on hold, with no buttons. An importer writes subscriptions held while the old store still bills them, so nobody is
  asked to pay twice.

## PHP API

```php
use WooSellingPlans\{Contract, ContractLine, Interval, Plan};
use WooSellingPlans\Wp\{Contracts, Plans};

$planId = Plans::upsert('shopify:gid://shopify/SellingPlan/1',
    new Plan('Monthly, 10% off', Interval::Month, discount: 10.0, productIds: [41], externalId: 'shopify:gid://shopify/SellingPlan/1'));
$contract = Contract::start(Plans::get($planId), $planId, $customerId, [new ContractLine(41, 2, 9.0)], new DateTimeImmutable());
Contracts::upsert('shopify:gid://shopify/SubscriptionContract/7', $contract->with(externalId: 'shopify:gid://shopify/SubscriptionContract/7'));
```

`Plans::applyOnly($product, true)` sells a product or variation on a plan only (on the object, not saved) and
`Plans::only($product)` tells whether it is.

Saving what a post already holds writes nothing. `Contract` is immutable and pure: `renewed()`, `failed()`,
`pause()`, `hold()`, `resume()`, `skip()`, `cancel()`, `due()`, `total()`, `toJson()`/`fromJson()`. Hooks:
`wp_woo_selling_plans_charge` (charge a renewal), `wp_woo_selling_plans_payment_token` (the card reference to keep
on a new contract) and `wp_woo_selling_plans_status` (a contract's status changed).

## Status

Built: plans, contracts, checkout, renewals, My Account and the admin, with unit tests;
`tools/site-test.sh` checks them on a real WordPress and WooCommerce. Still to do: Square card-on-file renewals ([issue #2](https://git.zephyrex.dev/JamesonRGrieve/wp-woo-selling-plans/issues/2)).

## Development

```
composer install   # also wires the pre-commit hook
bash tools/ci.sh <result dir>   # the whole gate, in podman: format, types, tests, coverage, ratchets, audit
```

## License

AGPL-3.0-or-later.
