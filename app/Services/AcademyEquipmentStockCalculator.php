<?php

namespace App\Services;

use DomainException;

class AcademyEquipmentStockCalculator
{
    private const MAX_STOCK = 2147483647;

    public function available(
        int $onHand,
        int $reserved
    ): int {
        $this->validateState($onHand, $reserved);

        return $onHand - $reserved;
    }

    public function isLowStock(
        int $onHand,
        int $reserved,
        int $threshold
    ): bool {
        if ($threshold < 0 || $threshold > self::MAX_STOCK) {
            throw new DomainException('Invalid stock threshold.');
        }

        return $this->available($onHand, $reserved) <= $threshold;
    }

    public function calculate(
        int $onHand,
        int $reserved,
        string $type,
        int $quantity
    ): array {
        $this->validateState($onHand, $reserved);

        if ($quantity < 1 || $quantity > self::MAX_STOCK) {
            throw new DomainException('Invalid stock quantity.');
        }

        $available = $onHand - $reserved;

        $stockDelta = 0;
        $reservedDelta = 0;

        switch ($type) {
            case 'stock_in':
            case 'adjustment_in':
                $stockDelta = $quantity;
                break;

            case 'stock_out':
            case 'adjustment_out':
                if ($quantity > $available) {
                    throw new DomainException(
                        'Insufficient available stock.'
                    );
                }

                $stockDelta = -$quantity;
                break;

            case 'reserve':
                if ($quantity > $available) {
                    throw new DomainException(
                        'Insufficient available stock.'
                    );
                }

                $reservedDelta = $quantity;
                break;

            case 'release':
                if ($quantity > $reserved) {
                    throw new DomainException(
                        'Cannot release unreserved stock.'
                    );
                }

                $reservedDelta = -$quantity;
                break;

            case 'fulfil':
                if ($quantity > $reserved) {
                    throw new DomainException(
                        'Cannot fulfil unreserved stock.'
                    );
                }

                $stockDelta = -$quantity;
                $reservedDelta = -$quantity;
                break;

            default:
                throw new DomainException(
                    'Unknown stock movement.'
                );
        }

        $after = $onHand + $stockDelta;
        $reservedAfter = $reserved + $reservedDelta;

        $this->validateState($after, $reservedAfter);

        return [
            'movement_type' => $type,
            'stock_delta' => $stockDelta,
            'reserved_delta' => $reservedDelta,
            'stock_before' => $onHand,
            'stock_after' => $after,
            'reserved_before' => $reserved,
            'reserved_after' => $reservedAfter,
            'available_before' => $available,
            'available_after' => $after - $reservedAfter,
        ];
    }

    public function lineTotal(
        int $priceMinor,
        int $quantity
    ): int {
        if (
            $priceMinor < 0
            || $priceMinor > 99999999
            || $quantity < 1
            || $quantity > self::MAX_STOCK
        ) {
            throw new DomainException('Invalid order line.');
        }

        if (
            $priceMinor > 0
            && $quantity > intdiv(99999999, $priceMinor)
        ) {
            throw new DomainException(
                'Order amount exceeds the supported payment limit.'
            );
        }

        return $priceMinor * $quantity;
    }

    private function validateState(
        int $onHand,
        int $reserved
    ): void {
        if (
            $onHand < 0
            || $reserved < 0
            || $onHand > self::MAX_STOCK
            || $reserved > $onHand
        ) {
            throw new DomainException('Invalid stock balance.');
        }
    }
}
