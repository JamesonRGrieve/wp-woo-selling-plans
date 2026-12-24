<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooSellingPlans;

use InvalidArgumentException;
use JsonException;

/**
 * A selling plan: buy on a schedule (every `count` `interval`s), optionally after a free trial, at a percentage
 * off or a fixed price per unit, for a limited number of billing cycles or until cancelled. The products it is
 * offered on are listed on the plan.
 */
final readonly class Plan
{
    /** @var list<int> */
    public array $productIds;

    /** @param list<int> $productIds */
    public function __construct(
        public string $name,
        public Interval $interval,
        public int $count = 1,
        public int $trialDays = 0,
        public float $discount = 0.0,
        public ?float $fixedPrice = null,
        public ?int $maxCycles = null,
        array $productIds = [],
        public bool $enabled = true,
        public ?string $externalId = null,
    ) {
        if (trim($name) === '') {
            throw new InvalidArgumentException('A plan needs a name.');
        }
        if ($count < 1 || $count > 365) {
            throw new InvalidArgumentException('A plan bills every 1 to 365 intervals.');
        }
        if ($trialDays < 0 || $trialDays > 730) {
            throw new InvalidArgumentException('A trial is 0 to 730 days.');
        }
        if ($discount < 0 || $discount >= 100) {
            throw new InvalidArgumentException('A discount is a percentage from 0 to under 100.');
        }
        if ($fixedPrice !== null && $fixedPrice < 0) {
            throw new InvalidArgumentException('A fixed price is not negative.');
        }
        if ($maxCycles !== null && $maxCycles < 1) {
            throw new InvalidArgumentException('A plan with a limit bills at least once.');
        }
        if ($externalId === '') {
            throw new InvalidArgumentException('An external ID is null or not empty.');
        }
        $productIds = array_values(array_unique($productIds));
        sort($productIds);
        if ($productIds !== [] && min($productIds) < 1) {
            throw new InvalidArgumentException('Product IDs are positive.');
        }
        $this->productIds = $productIds;
    }

    /** One unit's price on this plan, from the product's own price. */
    public function unitPrice(float $price): float
    {
        return round($this->fixedPrice ?? $price * (100.0 - $this->discount) / 100.0, 6);
    }

    /** @param list<int> $same other IDs of the same goods (translations) */
    public function offers(int $productId, int $parentId = 0, array $same = []): bool
    {
        return $this->enabled && array_intersect([$productId, $parentId, ...$same], $this->productIds) !== [];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'interval' => $this->interval->value,
            'count' => $this->count,
            'trialDays' => $this->trialDays,
            'discount' => $this->discount,
            'fixedPrice' => $this->fixedPrice,
            'maxCycles' => $this->maxCycles,
            'productIds' => $this->productIds,
            'enabled' => $this->enabled,
            'externalId' => $this->externalId,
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

    /** The plan stored by toJson(), or null when the value isn't one. */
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
        $name = $data['name'] ?? null;
        $interval = Interval::tryFrom(is_string($data['interval'] ?? null) ? $data['interval'] : '');
        $count = $data['count'] ?? 1;
        $trial = $data['trialDays'] ?? 0;
        $discount = $data['discount'] ?? 0.0;
        $fixed = $data['fixedPrice'] ?? null;
        $cycles = $data['maxCycles'] ?? null;
        $products = $data['productIds'] ?? [];
        $external = $data['externalId'] ?? null;
        if (!is_string($name) || $interval === null || !is_int($count) || !is_int($trial) || !(is_int($discount) || is_float($discount))
            || !(is_int($fixed) || is_float($fixed) || $fixed === null) || !(is_int($cycles) || $cycles === null) || !is_array($products)
            || !(is_string($external) || $external === null)) {
            return null;
        }
        try {
            return new self($name, $interval, $count, $trial, (float) $discount, $fixed === null ? null : (float) $fixed, $cycles, array_values(array_filter($products, is_int(...))), ($data['enabled'] ?? true) === true, $external);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
