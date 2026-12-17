<?php

namespace App\Actions\Orders;

use App\Models\IdempotencyKey;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\WarehouseStock;
use App\Services\CreditLedgerService;
use App\Services\DiscountAllocationService;
use DomainException;
use Illuminate\Support\Facades\DB;

class ProcessPartialRefundAction
{
    public function __construct(
        private readonly DiscountAllocationService $discountService,
        private readonly CreditLedgerService $creditLedgerService,
    ) {}

    /**
     * Proses partial refund untuk item yang sudah dikirim.
     *
     * @param  array<int, array{order_item_id: int, qty: int}>  $items
     */
    public function execute(Order $order, array $items, ?string $idempotencyKey = null, ?int $userId = null): Order
    {
        return DB::transaction(function () use ($order, $items, $idempotencyKey, $userId): Order {
            $lockedOrder = Order::where('id', $order->id)->lockForUpdate()->firstOrFail();

            if ($idempotencyKey !== null) {
                $existing = IdempotencyKey::where('key', $idempotencyKey)->first();
                if ($existing) {
                    return Order::with(['customer', 'items.product', 'items.warehouse'])
                        ->findOrFail($existing->response_body['order_id'] ?? $lockedOrder->id);
                }
            }

            $requestedQty = [];
            foreach ($items as $entry) {
                $itemId = (int) $entry['order_item_id'];
                $requestedQty[$itemId] = ($requestedQty[$itemId] ?? 0) + (int) $entry['qty'];
            }
            ksort($requestedQty);

            $lockedItems = [];
            $stockQty = [];
            $totalRefund = 0;

            foreach ($requestedQty as $itemId => $qty) {
                $item = OrderItem::where('order_id', $lockedOrder->id)
                    ->where('id', $itemId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($qty <= 0 || $qty > $item->qtyRefundable()) {
                    throw new DomainException("Invalid refund qty for item #{$item->id}.");
                }

                $totalRefund += $this->discountService->calculateItemRefundAmount($lockedOrder, $item, $qty);

                $key = "{$item->warehouse_id}:{$item->product_id}";
                $stockQty[$key] = [
                    'warehouse_id' => $item->warehouse_id,
                    'product_id' => $item->product_id,
                    'qty' => ($stockQty[$key]['qty'] ?? 0) + $qty,
                ];
                $lockedItems[] = ['item' => $item, 'qty' => $qty];
            }

            uasort($stockQty, fn (array $a, array $b) => [$a['warehouse_id'], $a['product_id']]
                <=> [$b['warehouse_id'], $b['product_id']]);

            $lockedStocks = [];
            foreach ($stockQty as $key => $row) {
                $lockedStocks[$key] = WarehouseStock::where('warehouse_id', $row['warehouse_id'])
                    ->where('product_id', $row['product_id'])
                    ->lockForUpdate()
                    ->firstOrFail();
            }

            $totalRefund = min($totalRefund, $lockedOrder->remainingRefundable());

            foreach ($lockedItems as ['item' => $item, 'qty' => $qty]) {
                $item->qty_refunded += $qty;
                $item->save();
            }

            foreach ($stockQty as $key => $row) {
                $lockedStocks[$key]->increment('stock_quarantine', $row['qty']);
            }

            $lockedOrder->refunded_amount += $totalRefund;
            $lockedOrder->save();

            if ($totalRefund > 0) {
                $this->creditLedgerService->credit(
                    customer: $lockedOrder->customer,
                    amount: $totalRefund,
                    reference: $lockedOrder,
                    notes: "Partial refund for {$lockedOrder->invoice_no}",
                    userId: $userId,
                );
            }

            $freshOrder = $lockedOrder->fresh(['customer', 'items.product', 'items.warehouse']);

            if ($idempotencyKey !== null) {
                IdempotencyKey::create([
                    'key' => $idempotencyKey,
                    'endpoint' => "orders/{$lockedOrder->id}/refund",
                    'response_status' => 200,
                    'response_body' => ['order_id' => $freshOrder->id],
                    'created_at' => now(),
                ]);
            }

            return $freshOrder;
        });
    }
}
