<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderCancelRemainingTest extends TestCase
{
    use RefreshDatabase;

    public function test_cancels_remaining_unshipped_items_and_restores_stock_and_credit(): void
    {
        [$order, $item, $stock, $customer] = $this->makePartiallyShippedOrder();
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        $this->postJson("/api/orders/{$order->id}/cancel-remaining")
            ->assertOk()
            ->assertJsonPath('data.status', OrderStatus::COMPLETED->value)
            ->assertJsonPath('data.items.0.qty_cancelled', 1);

        $this->assertSame(1, $item->fresh()->qty_cancelled);
        $this->assertSame(10, $stock->fresh()->stock_on_hand);
        $this->assertSame(2, $stock->fresh()->stock_reserved);
        $this->assertSame(0, $stock->fresh()->stock_quarantine);
        $this->assertSame(1_054_500, $customer->fresh()->credit_used);

        $this->assertDatabaseHas('credit_ledgers', [
            'customer_id' => $customer->id,
            'type' => 'credit',
            'amount' => 1_054_500,
            'balance_after' => 1_054_500,
            'reference_type' => Order::class,
            'reference_id' => $order->id,
        ]);
    }

    public function test_rejects_cancel_remaining_when_status_is_not_partially_shipped(): void
    {
        [$order, $item, $stock, $customer] = $this->makePartiallyShippedOrder();
        $order->update(['status' => OrderStatus::CONFIRMED]);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        $this->postJson("/api/orders/{$order->id}/cancel-remaining")
            ->assertStatus(409);

        $this->assertSame(OrderStatus::CONFIRMED, $order->fresh()->status);
        $this->assertSame(0, $item->fresh()->qty_cancelled);
        $this->assertSame(3, $stock->fresh()->stock_reserved);
        $this->assertSame(2_109_000, $customer->fresh()->credit_used);
        $this->assertDatabaseCount('credit_ledgers', 0);
    }

    public function test_cancel_remaining_is_idempotent(): void
    {
        [$order, $item, $stock, $customer] = $this->makePartiallyShippedOrder();
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        $payload = ['idempotency_key' => 'cancel-remaining-key-1'];

        $this->postJson("/api/orders/{$order->id}/cancel-remaining", $payload)->assertOk();
        $this->postJson("/api/orders/{$order->id}/cancel-remaining", $payload)->assertOk();

        $this->assertSame(1, $item->fresh()->qty_cancelled);
        $this->assertSame(2, $stock->fresh()->stock_reserved);
        $this->assertSame(1_054_500, $customer->fresh()->credit_used);
        $this->assertDatabaseCount('credit_ledgers', 1);
        $this->assertDatabaseCount('idempotency_keys', 1);
    }

    private function makePartiallyShippedOrder(): array
    {
        $user = User::factory()->create(['role' => 'admin']);
        $customer = Customer::create([
            'name' => 'PT Uji Coba',
            'email' => 'cancel@example.com',
            'credit_limit' => 50_000_000,
            'credit_used' => 2_109_000,
        ]);
        $warehouse = Warehouse::create(['code' => 'WH-CXL', 'name' => 'Gudang Cancel']);
        $product = Product::create(['sku' => 'SKU-CXL', 'name' => 'Produk Cancel', 'price' => 1_000_000]);

        $stock = WarehouseStock::create([
            'warehouse_id' => $warehouse->id,
            'product_id' => $product->id,
            'stock_on_hand' => 10,
            'stock_reserved' => 3,
            'stock_quarantine' => 0,
        ]);

        $order = Order::create([
            'invoice_no' => 'INV-CXL-001',
            'customer_id' => $customer->id,
            'status' => OrderStatus::PARTIALLY_SHIPPED,
            'subtotal' => 2_000_000,
            'discount_amount' => 100_000,
            'tax_amount' => 209_000,
            'grand_total' => 2_109_000,
            'refunded_amount' => 0,
            'max_refundable' => 2_109_000,
            'created_by' => $user->id,
        ]);

        $item = OrderItem::create([
            'order_id' => $order->id,
            'warehouse_id' => $warehouse->id,
            'product_id' => $product->id,
            'unit_price' => 1_000_000,
            'qty_ordered' => 2,
            'qty_shipped' => 1,
            'qty_cancelled' => 0,
            'qty_refunded' => 0,
            'allocated_discount' => 100_000,
        ]);

        return [$order, $item, $stock, $customer];
    }
}
