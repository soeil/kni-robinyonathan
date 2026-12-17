<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;

class DiscountAllocationService
{
    private const TAX_PERCENT = 11;

    /**
     * Hitung nominal refund untuk item tertentu.
     */
    public function calculateItemRefundAmount(Order $order, OrderItem $item, int $refundQty): int
    {
        return $this->calculateNextItemAmount($item, $refundQty);
    }

    /**
     * Hitung nilai item yang dibatalkan (belum dikirim), diskon proporsional + PPN 11%.
     */
    public function calculateItemCancellationAmount(Order $order, OrderItem $item, int $cancelQty): int
    {
        return $this->calculateNextItemAmount($item, $cancelQty);
    }

    private function calculateNextItemAmount(OrderItem $item, int $qty): int
    {
        $alreadyConsumed = $item->qty_refunded + $item->qty_cancelled;

        return $this->cumulativeItemRefund($item, $alreadyConsumed + $qty)
            - $this->cumulativeItemRefund($item, $alreadyConsumed);
    }

    private function cumulativeItemRefund(OrderItem $item, int $qty): int
    {
        if ($qty <= 0 || $item->qty_ordered <= 0) {
            return 0;
        }

        $grossAmount = $item->unit_price * $qty;
        $proportionalDiscount = self::roundDiv($item->allocated_discount * $qty, $item->qty_ordered);
        $netAmount = max(0, $grossAmount - $proportionalDiscount);
        $tax = self::roundDiv($netAmount * self::TAX_PERCENT, 100);

        return $netAmount + $tax;
    }

    private static function roundDiv(int $numerator, int $denominator): int
    {
        return intdiv(2 * $numerator + $denominator, 2 * $denominator);
    }
}
