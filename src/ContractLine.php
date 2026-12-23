<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooSellingPlans;

use InvalidArgumentException;

/** One product on a contract: how many each renewal, at what unit price. */
final readonly class ContractLine
{
    public function __construct(
        public int $productId,
        public int $quantity,
        public float $unitPrice,
    ) {
        if ($productId < 1 || $quantity < 1 || $unitPrice < 0) {
            throw new InvalidArgumentException('A contract line has a product, a quantity of at least 1 and a price that is not negative.');
        }
    }

    /** @return array{int, int, float} */
    public function toArray(): array
    {
        return [$this->productId, $this->quantity, $this->unitPrice];
    }

    public static function fromArray(mixed $value): ?self
    {
        if (!is_array($value)) {
            return null;
        }
        $product = $value[0] ?? null;
        $quantity = $value[1] ?? null;
        $price = $value[2] ?? null;
        if (!is_int($product) || !is_int($quantity) || !(is_int($price) || is_float($price))) {
            return null;
        }
        try {
            return new self($product, $quantity, (float) $price);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
