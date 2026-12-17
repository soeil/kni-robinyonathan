<?php

namespace App\Actions\Orders;

use App\Enums\OrderStatus;
use App\Models\IdempotencyKey;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\WarehouseStock;
use App\Services\CreditLedgerService;
use App\Services\DiscountAllocationService;
use App\Services\OrderStateMachine;
use DomainException;
use Illuminate\Support\Facades\DB;

class CancelRemainingAction
{
    public function __construct(
        private readonly DiscountAllocationService $discountService,
        private readonly CreditLedgerService $creditLedgerService,
        private readonly OrderStateMachine $stateMachine,
    ) {}

    public function execute(Order $order, ?string $idempotencyKey = null, ?int $userId = null): Order
    {
        return DB::transaction(function () use ($order, $idempotencyKey, $userId): Order {
            $lockedOrder = Order::where('id', $order->id)->lockForUpdate()->firstOrFail();

            if ($idempotencyKey !== null) {
                $existing = IdempotencyKey::where('key', $idempotencyKey)->first();
                if ($existing) {
                    return Order::with(['customer', 'items.product', 'items.warehouse'])
                        ->findOrFail($existing->response_body['order_id'] ?? $lockedOrder->id);
                }
            }

            if ($lockedOrder->status !== OrderStatus::PARTIALLY_SHIPPED) {
                throw new DomainException('Hanya order partially_shipped yang dapat membatalkan sisa item.');
            }

            $items = OrderItem::where('order_id', $lockedOrder->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $lockedItems = [];
            $stockQty = [];
            $totalCredit = 0;

            foreach ($items as $item) {
                $qty = $item->qtyUnshipped();
                if ($qty <= 0) {
                    continue;
                }

                $totalCredit += $this->discountService->calculateItemCancellationAmount($lockedOrder, $item, $qty);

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

            foreach ($lockedItems as ['item' => $item, 'qty' => $qty]) {
                $item->qty_cancelled += $qty;
                $item->save();
            }

            foreach ($stockQty as $key => $row) {
                $stock = $lockedStocks[$key];
                $stock->stock_reserved = max(0, $stock->stock_reserved - $row['qty']);
                $stock->save();
            }

            $this->stateMachine->transition($lockedOrder, OrderStatus::COMPLETED);

            if ($totalCredit > 0) {
                $this->creditLedgerService->credit(
                    customer: $lockedOrder->customer,
                    amount: $totalCredit,
                    reference: $lockedOrder,
                    notes: "Cancel remaining items for {$lockedOrder->invoice_no}",
                    userId: $userId,
                );
            }

            $freshOrder = $lockedOrder->fresh(['customer', 'items.product', 'items.warehouse']);

            if ($idempotencyKey !== null) {
                IdempotencyKey::create([
                    'key' => $idempotencyKey,
                    'endpoint' => "orders/{$lockedOrder->id}/cancel-remaining",
                    'response_status' => 200,
                    'response_body' => ['order_id' => $freshOrder->id],
                    'created_at' => now(),
                ]);
            }

            return $freshOrder;
        });
    }
}
