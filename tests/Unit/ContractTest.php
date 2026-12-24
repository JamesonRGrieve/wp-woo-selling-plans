<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooSellingPlans\Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use WooSellingPlans\Contract;
use WooSellingPlans\ContractLine;
use WooSellingPlans\ContractStatus;
use WooSellingPlans\Interval;
use WooSellingPlans\Plan;

final class ContractTest extends TestCase
{
    public function testMonthsKeepTheAnchorDayThroughShortMonths(): void
    {
        $jan31 = new DateTimeImmutable('2027-01-31T10:00:00Z');

        $feb = Interval::Month->add($jan31, 1);
        self::assertSame('2027-02-28T10:00:00', $feb->format('Y-m-d\TH:i:s'));
        self::assertSame('2027-03-31', Interval::Month->add($feb, 1, 31)->format('Y-m-d'));
        self::assertSame('2028-02-29', Interval::Year->add(new DateTimeImmutable('2027-02-28'), 1, 29)->format('Y-m-d'));
        self::assertSame('2027-12-15', Interval::Month->add(new DateTimeImmutable('2027-09-15'), 3)->format('Y-m-d'));
        self::assertSame('2027-01-15', Interval::Week->add(new DateTimeImmutable('2027-01-01'), 2)->format('Y-m-d'));
    }

    public function testStartBillsTheFirstCycleOrWaitsOutTheTrial(): void
    {
        $now = new DateTimeImmutable('2027-01-31T10:00:00Z');
        $lines = [new ContractLine(41, 2, 9.0)];

        $paid = Contract::start(new Plan('Monthly', Interval::Month), 5, 7, $lines, $now);
        self::assertSame(1, $paid->cycles);
        self::assertSame('2027-02-28T10:00:00Z', Contract::time($paid->nextBillingAt));
        self::assertSame(18.0, $paid->total());

        $trial = Contract::start(new Plan('Trial', Interval::Month, trialDays: 14), 5, 7, $lines, $now);
        self::assertSame(0, $trial->cycles);
        self::assertSame('2027-02-14T10:00:00Z', Contract::time($trial->nextBillingAt));

        self::assertSame(ContractStatus::Expired, Contract::start(new Plan('Once', Interval::Month, maxCycles: 1), 5, 7, $lines, $now)->status);
    }

    public function testRenewalsAdvanceAndExpireAfterTheLastCycle(): void
    {
        $now = new DateTimeImmutable('2027-01-31T10:00:00Z');
        $contract = Contract::start(new Plan('Three', Interval::Month, maxCycles: 3), 5, 7, [new ContractLine(41, 1, 10.0)], $now);

        self::assertFalse($contract->due($now));
        self::assertTrue($contract->due(new DateTimeImmutable('2027-02-28T10:00:00Z')));
        $second = $contract->renewed(new DateTimeImmutable('2027-02-28T10:00:00Z'));
        self::assertSame('2027-03-31', $second->nextBillingAt->format('Y-m-d'), 'back on the anchor day');
        self::assertSame(ContractStatus::Active, $second->status);
        $third = $second->renewed(new DateTimeImmutable('2027-03-31T10:00:00Z'));
        self::assertSame(ContractStatus::Expired, $third->status);
        self::assertSame(3, $third->cycles);
        $this->expectException(InvalidArgumentException::class);
        $third->renewed(new DateTimeImmutable('2027-04-30T10:00:00Z'));
    }

    public function testFailedRenewalsRetryThenCancel(): void
    {
        $now = new DateTimeImmutable('2027-03-01T00:00:00Z');
        $contract = Contract::start(new Plan('Monthly', Interval::Month), 5, 7, [new ContractLine(41, 1, 10.0)], new DateTimeImmutable('2027-02-01T00:00:00Z'));

        $once = $contract->failed($now);
        self::assertSame(ContractStatus::PastDue, $once->status);
        self::assertSame('2027-03-03', $once->nextBillingAt->format('Y-m-d'));
        $paid = $once->renewed($now);
        self::assertSame(0, $paid->failedAttempts);
        self::assertSame(ContractStatus::Active, $paid->status);
        self::assertSame(ContractStatus::Cancelled, $contract->failed($now)->failed($now)->failed($now)->status);
    }

    public function testPauseResumeSkipAndCancel(): void
    {
        $contract = Contract::start(new Plan('Weekly', Interval::Week), 5, 7, [new ContractLine(41, 1, 10.0)], new DateTimeImmutable('2027-01-01T00:00:00Z'));

        self::assertSame('2027-01-15', $contract->skip()->nextBillingAt->format('Y-m-d'));
        $resumed = $contract->pause()->resume(new DateTimeImmutable('2027-01-20T00:00:00Z'));
        self::assertSame('2027-01-22', $resumed->nextBillingAt->format('Y-m-d'), 'missed weeks are skipped');
        self::assertSame(ContractStatus::Active, $resumed->status);
        $cancelled = $contract->cancel(new DateTimeImmutable('2027-01-03T00:00:00Z'));
        self::assertSame(ContractStatus::Cancelled, $cancelled->status);
        self::assertFalse($cancelled->due(new DateTimeImmutable('2030-01-01')));
        $this->expectException(InvalidArgumentException::class);
        $contract->pause()->skip();
    }

    public function testAHeldContractStaysPausedUntilTheShopResumesIt(): void
    {
        $now = new DateTimeImmutable('2027-01-10T10:00:00Z');
        $held = Contract::start(new Plan('Monthly', Interval::Month), 5, 7, [new ContractLine(41, 1, 9.0)], $now)->hold();

        self::assertTrue($held->held);
        self::assertSame(ContractStatus::Paused, $held->status);
        self::assertFalse($held->due($now->modify('+1 year')), 'never billed while held');
        self::assertTrue($held->with(nextBillingAt: $now)->held, 'moving its next billing keeps the hold');
        self::assertTrue(Contract::fromJson($held->toJson())?->held);

        $resumed = $held->resume($now->modify('+45 days'));
        self::assertFalse($resumed->held);
        self::assertSame(ContractStatus::Active, $resumed->status);
        self::assertSame('2027-03-10T10:00:00Z', Contract::time($resumed->nextBillingAt), 'the date missed while held is skipped');
        self::assertFalse($held->cancel($now)->held);

        $stored = json_decode($resumed->toJson(), true);
        self::assertIsArray($stored);
        unset($stored['held']);
        self::assertFalse(Contract::fromJson(json_encode($stored, JSON_THROW_ON_ERROR))?->held, 'a contract saved before holds existed is not held');

        $this->expectException(InvalidArgumentException::class);
        $resumed->with(held: true);
    }

    public function testRoundTripsThroughJson(): void
    {
        $contract = Contract::start(new Plan('Monthly', Interval::Month, discount: 10.0), 5, 7, [new ContractLine(41, 2, 9.0), new ContractLine(42, 1, 4.5)], new DateTimeImmutable('2027-01-31T10:00:00Z'), 'CAD', 'square_credit_card', 'ccof:abc')->with(externalId: 'shopify:gid://shopify/SubscriptionContract/1');
        $copy = Contract::fromJson($contract->toJson());

        self::assertNotNull($copy);
        self::assertTrue($contract->equals($copy));
        self::assertNull(Contract::fromJson('{"customerId": 7}'));
        self::assertNull(Contract::fromJson('nope'));
    }

    public function testPlansPriceAndValidate(): void
    {
        $plan = new Plan('Coffee club', Interval::Month, 2, discount: 15.0, productIds: [42, 41, 42]);

        self::assertSame([41, 42], $plan->productIds);
        self::assertSame(8.5, $plan->unitPrice(10.0));
        self::assertSame(6.0, (new Plan('Fixed', Interval::Week, fixedPrice: 6.0))->unitPrice(10.0));
        self::assertTrue($plan->offers(99, 41), 'a variation of an offered product');
        self::assertFalse($plan->offers(99));
        self::assertTrue($plan->offers(98, 97, [41]), 'a translation of an offered product');
        $copy = Plan::fromJson($plan->toJson());
        self::assertNotNull($copy);
        self::assertTrue($plan->equals($copy));
        foreach ([
            static fn() => new Plan(' ', Interval::Day),
            static fn() => new Plan('x', Interval::Day, 0),
            static fn() => new Plan('x', Interval::Day, discount: 100.0),
            static fn() => new Plan('x', Interval::Day, maxCycles: 0),
            static fn() => new ContractLine(1, 0, 1.0),
        ] as $make) {
            try {
                $make();
                self::fail('accepted an invalid plan');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
