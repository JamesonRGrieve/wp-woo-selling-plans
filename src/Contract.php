<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooSellingPlans;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use InvalidArgumentException;
use JsonException;

/**
 * A customer's subscription: what renews (lines), on what schedule (a copy of the plan's interval, so editing the
 * plan doesn't move existing contracts), when it next bills, and how it pays. Immutable: each change returns a new
 * contract. `cycles` counts billings paid, the first order included; a trial's start isn't one. A held contract is
 * paused and only the shop may change it, such as one another store still bills until the customer has moved.
 */
final readonly class Contract
{
    private const TIME = 'Y-m-d\TH:i:s\Z';

    /** @var list<ContractLine> */
    public array $lines;

    /** @param list<ContractLine> $lines */
    public function __construct(
        public int $customerId,
        array $lines,
        public Interval $interval,
        public int $count,
        public DateTimeImmutable $nextBillingAt,
        public ContractStatus $status = ContractStatus::Active,
        public int $planId = 0,
        public ?int $maxCycles = null,
        public int $cycles = 0,
        public int $failedAttempts = 0,
        public ?int $anchorDay = null,
        public string $currency = '',
        public string $paymentMethod = '',
        public string $paymentToken = '',
        public ?string $externalId = null,
        public ?DateTimeImmutable $startedAt = null,
        public ?DateTimeImmutable $endedAt = null,
        public bool $held = false,
    ) {
        if ($customerId < 1) {
            throw new InvalidArgumentException('A contract belongs to a customer.');
        }
        if ($lines === []) {
            throw new InvalidArgumentException('A contract renews at least one product.');
        }
        if ($count < 1 || $cycles < 0 || $failedAttempts < 0 || ($maxCycles !== null && $maxCycles < 1)) {
            throw new InvalidArgumentException('A contract\'s counts are not negative and it bills every 1 or more intervals.');
        }
        if ($anchorDay !== null && ($anchorDay < 1 || $anchorDay > 31)) {
            throw new InvalidArgumentException('An anchor day is a day of the month.');
        }
        if ($held && $status !== ContractStatus::Paused) {
            throw new InvalidArgumentException('A held contract is paused.');
        }
        if ($externalId === '') {
            throw new InvalidArgumentException('An external ID is null or not empty.');
        }
        $this->lines = $lines;
    }

    /**
     * A new contract from a plan, starting now: after the plan's trial if it has one (nothing paid yet), else
     * with the first billing paid by the order that started it.
     *
     * @param list<ContractLine> $lines
     */
    public static function start(Plan $plan, int $planId, int $customerId, array $lines, DateTimeImmutable $now, string $currency = '', string $paymentMethod = '', string $paymentToken = ''): self
    {
        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $trial = $plan->trialDays > 0;
        $next = $trial ? $now->modify(sprintf('+%d days', $plan->trialDays)) : $plan->interval->add($now, $plan->count);
        $contract = new self($customerId, $lines, $plan->interval, $plan->count, $next, ContractStatus::Active, $planId, $plan->maxCycles, $trial ? 0 : 1, 0, (int) ($trial ? $next : $now)->format('j'), $currency, $paymentMethod, $paymentToken, null, $now);

        return $contract->expiredIfDone($now);
    }

    public function total(): float
    {
        return round(array_sum(array_map(static fn(ContractLine $line): float => $line->unitPrice * $line->quantity, $this->lines)), 6);
    }

    /** Whether a renewal should be billed now. */
    public function due(DateTimeImmutable $now): bool
    {
        return ($this->status === ContractStatus::Active || $this->status === ContractStatus::PastDue) && $this->nextBillingAt <= $now;
    }

    /** A renewal was paid: one more cycle, the next billing one interval on, or expired when the plan's cycles are done. */
    public function renewed(DateTimeImmutable $now): self
    {
        $this->assertOpen();

        return $this->with(
            status: ContractStatus::Active,
            cycles: $this->cycles + 1,
            failedAttempts: 0,
            nextBillingAt: $this->interval->add($this->nextBillingAt, $this->count, $this->anchorDay),
        )->expiredIfDone($now);
    }

    /** A renewal wasn't paid: past due, retried after `$retryDays`, cancelled once `$maxAttempts` have failed. */
    public function failed(DateTimeImmutable $now, int $maxAttempts = 3, int $retryDays = 2): self
    {
        $this->assertOpen();
        $attempts = $this->failedAttempts + 1;
        if ($attempts >= $maxAttempts) {
            return $this->with(status: ContractStatus::Cancelled, failedAttempts: $attempts, endedAt: $now);
        }

        return $this->with(status: ContractStatus::PastDue, failedAttempts: $attempts, nextBillingAt: $now->modify(sprintf('+%d days', max(1, $retryDays))));
    }

    public function pause(): self
    {
        $this->assertOpen();

        return $this->with(status: ContractStatus::Paused);
    }

    /** Pauses the contract until the shop resumes it: the customer can't. */
    public function hold(): self
    {
        $this->assertOpen();

        return $this->with(status: ContractStatus::Paused, held: true);
    }

    /** Resumes a paused or held contract; billing dates missed while paused are skipped, not charged. */
    public function resume(DateTimeImmutable $now): self
    {
        if ($this->status !== ContractStatus::Paused) {
            throw new InvalidArgumentException('Only a paused contract resumes.');
        }
        $next = $this->nextBillingAt;
        while ($next < $now) {
            $next = $this->interval->add($next, $this->count, $this->anchorDay);
        }

        return $this->with(status: ContractStatus::Active, nextBillingAt: $next);
    }

    /** Skips the next billing: it moves one interval on. */
    public function skip(): self
    {
        if ($this->status !== ContractStatus::Active) {
            throw new InvalidArgumentException('Only an active contract skips a billing.');
        }

        return $this->with(nextBillingAt: $this->interval->add($this->nextBillingAt, $this->count, $this->anchorDay));
    }

    public function cancel(DateTimeImmutable $now): self
    {
        $this->assertOpen();

        return $this->with(status: ContractStatus::Cancelled, endedAt: $now);
    }

    /** @param list<ContractLine>|null $lines */
    public function with(
        ?ContractStatus $status = null,
        ?int $cycles = null,
        ?int $failedAttempts = null,
        ?DateTimeImmutable $nextBillingAt = null,
        ?DateTimeImmutable $endedAt = null,
        ?array $lines = null,
        ?string $externalId = null,
        ?string $paymentToken = null,
        ?bool $held = null,
    ): self {
        return new self(
            $this->customerId,
            $lines ?? $this->lines,
            $this->interval,
            $this->count,
            $nextBillingAt ?? $this->nextBillingAt,
            $status ?? $this->status,
            $this->planId,
            $this->maxCycles,
            $cycles ?? $this->cycles,
            $failedAttempts ?? $this->failedAttempts,
            $this->anchorDay,
            $this->currency,
            $this->paymentMethod,
            $paymentToken ?? $this->paymentToken,
            $externalId ?? $this->externalId,
            $this->startedAt,
            $endedAt ?? $this->endedAt,
            $held ?? ($this->held && ($status === null || $status === ContractStatus::Paused)),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'customerId' => $this->customerId,
            'lines' => array_map(static fn(ContractLine $line): array => $line->toArray(), $this->lines),
            'interval' => $this->interval->value,
            'count' => $this->count,
            'nextBillingAt' => self::time($this->nextBillingAt),
            'status' => $this->status->value,
            'planId' => $this->planId,
            'maxCycles' => $this->maxCycles,
            'cycles' => $this->cycles,
            'failedAttempts' => $this->failedAttempts,
            'anchorDay' => $this->anchorDay,
            'currency' => $this->currency,
            'paymentMethod' => $this->paymentMethod,
            'paymentToken' => $this->paymentToken,
            'externalId' => $this->externalId,
            'startedAt' => $this->startedAt === null ? null : self::time($this->startedAt),
            'endedAt' => $this->endedAt === null ? null : self::time($this->endedAt),
            'held' => $this->held,
        ];
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    public function equals(self $other): bool
    {
        return $this->toJson() === $other->toJson();
    }

    /** The contract stored by toJson(), or null when the value isn't one. */
    public static function fromJson(mixed $json): ?self
    {
        try {
            $data = is_string($json) && $json !== '' ? json_decode($json, true, 8, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            return null;
        }
        if (!is_array($data)) {
            return null;
        }
        $customer = $data['customerId'] ?? null;
        $rawLines = $data['lines'] ?? null;
        $interval = Interval::tryFrom(is_string($data['interval'] ?? null) ? $data['interval'] : '');
        $status = ContractStatus::tryFrom(is_string($data['status'] ?? null) ? $data['status'] : '');
        $next = self::parse($data['nextBillingAt'] ?? null);
        $ints = [];
        foreach (['count', 'planId', 'cycles', 'failedAttempts'] as $key) {
            $value = $data[$key] ?? null;
            if (!is_int($value)) {
                return null;
            }
            $ints[$key] = $value;
        }
        $maxCycles = $data['maxCycles'] ?? null;
        $anchor = $data['anchorDay'] ?? null;
        $strings = [];
        foreach (['currency', 'paymentMethod', 'paymentToken'] as $key) {
            $value = $data[$key] ?? '';
            if (!is_string($value)) {
                return null;
            }
            $strings[$key] = $value;
        }
        $external = $data['externalId'] ?? null;
        if (!is_int($customer) || !is_array($rawLines) || $interval === null || $status === null || $next === null
            || !(is_int($maxCycles) || $maxCycles === null) || !(is_int($anchor) || $anchor === null) || !(is_string($external) || $external === null)) {
            return null;
        }
        $lines = [];
        foreach ($rawLines as $raw) {
            $line = ContractLine::fromArray($raw);
            if ($line === null) {
                return null;
            }
            $lines[] = $line;
        }
        try {
            return new self($customer, $lines, $interval, $ints['count'], $next, $status, $ints['planId'], $maxCycles, $ints['cycles'], $ints['failedAttempts'], $anchor, $strings['currency'], $strings['paymentMethod'], $strings['paymentToken'], $external, self::parse($data['startedAt'] ?? null), self::parse($data['endedAt'] ?? null), ($data['held'] ?? false) === true);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public static function time(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format(self::TIME);
    }

    public static function parse(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'));
        } catch (Exception) {
            return null;
        }
    }

    private function expiredIfDone(DateTimeImmutable $now): self
    {
        return $this->maxCycles !== null && $this->cycles >= $this->maxCycles && $this->status === ContractStatus::Active
            ? $this->with(status: ContractStatus::Expired, endedAt: $now)
            : $this;
    }

    private function assertOpen(): void
    {
        if (!$this->status->open()) {
            throw new InvalidArgumentException('The contract has ended.');
        }
    }
}
