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

class OrderPartialRefundTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_fetch_orders(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($user);

        $customer = Customer::create([
            'name' => 'PT Uji Coba',
            'email' => 'uji@example.com',
            'credit_limit' => 50_000_000,
            'credit_used' => 0,
        ]);

        Order::create([
            'invoice_no' => 'INV-TEST-001',
            'customer_id' => $customer->id,
            'status' => OrderStatus::PARTIALLY_SHIPPED,
            'subtotal' => 1_000_000,
            'discount_amount' => 0,
            'tax_amount' => 110_000,
            'grand_total' => 1_110_000,
            'refunded_amount' => 0,
            'max_refundable' => 1_110_000,
            'created_by' => $user->id,
        ]);

        $this->getJson('/api/orders')
            ->assertOk()
            ->assertJsonFragment(['invoice_no' => 'INV-TEST-001']);
    }

    public function test_guest_cannot_access_orders(): void
    {
        $this->getJson('/api/orders')->assertUnauthorized();
    }

    public function test_partial_refund_rejects_excess_qty(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($user);

        $customer = Customer::create([
            'name' => 'PT Uji Coba',
            'email' => 'uji2@example.com',
            'credit_limit' => 50_000_000,
            'credit_used' => 1_110_000,
        ]);

        $warehouse = Warehouse::create(['code' => 'WH-TST', 'name' => 'Gudang Test']);
        $product = Product::create(['sku' => 'SKU-TST', 'name' => 'Produk Test', 'price' => 1_000_000]);

        WarehouseStock::create([
            'warehouse_id' => $warehouse->id,
            'product_id' => $product->id,
            'stock_on_hand' => 10,
            'stock_reserved' => 0,
            'stock_quarantine' => 0,
        ]);

        $order = Order::create([
            'invoice_no' => 'INV-TEST-002',
            'customer_id' => $customer->id,
            'status' => OrderStatus::PARTIALLY_SHIPPED,
            'subtotal' => 1_000_000,
            'discount_amount' => 0,
            'tax_amount' => 110_000,
            'grand_total' => 1_110_000,
            'refunded_amount' => 0,
            'max_refundable' => 1_110_000,
            'created_by' => $user->id,
        ]);

        $item = OrderItem::create([
            'order_id' => $order->id,
            'warehouse_id' => $warehouse->id,
            'product_id' => $product->id,
            'unit_price' => 1_000_000,
            'qty_ordered' => 1,
            'qty_shipped' => 1,
            'qty_cancelled' => 0,
            'qty_refunded' => 0,
            'allocated_discount' => 0,
        ]);

        $this->postJson("/api/orders/{$order->id}/refund", [
            'items' => [
                ['order_item_id' => $item->id, 'qty' => 2],
            ],
        ])->assertStatus(409);
    }

    public function test_partial_refund_uses_proportional_discount_tax_and_quarantine(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($user);

        $customer = Customer::create([
            'name' => 'PT Uji Coba',
            'email' => 'uji3@example.com',
            'credit_limit' => 50_000_000,
            'credit_used' => 2_109_000,
        ]);
        $warehouse = Warehouse::create(['code' => 'WH-TST3', 'name' => 'Gudang Test 3']);
        $product = Product::create(['sku' => 'SKU-TST3', 'name' => 'Produk Test 3', 'price' => 1_000_000]);

        $stock = WarehouseStock::create([
            'warehouse_id' => $warehouse->id,
            'product_id' => $product->id,
            'stock_on_hand' => 10,
            'stock_reserved' => 0,
            'stock_quarantine' => 0,
        ]);

        $order = Order::create([
            'invoice_no' => 'INV-TEST-003',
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

        // Diskon proporsional 50.000, net 950.000, PPN 11% 104.500 => refund 1.054.500.
        $this->postJson("/api/orders/{$order->id}/refund", [
            'items' => [
                ['order_item_id' => $item->id, 'qty' => 1],
            ],
        ])->assertOk()
            ->assertJsonPath('data.refunded_amount', 1_054_500);

        $this->assertSame(10, $stock->fresh()->stock_on_hand);
        $this->assertSame(1, $stock->fresh()->stock_quarantine);
        $this->assertSame(1_054_500, $customer->fresh()->credit_used);
    }

    public function test_cumulative_partial_refunds_do_not_drift_and_never_exceed_max_refundable(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($user);

        $customer = Customer::create([
            'name' => 'PT Uji Coba',
            'email' => 'uji4@example.com',
            'credit_limit' => 50_000_000,
            'credit_used' => 7_659,
        ]);
        $warehouse = Warehouse::create(['code' => 'WH-TST4', 'name' => 'Gudang Test 4']);
        $product = Product::create(['sku' => 'SKU-TST4', 'name' => 'Produk Test 4', 'price' => 1_000]);

        WarehouseStock::create([
            'warehouse_id' => $warehouse->id,
            'product_id' => $product->id,
            'stock_on_hand' => 10,
            'stock_reserved' => 0,
            'stock_quarantine' => 0,
        ]);

        $order = Order::create([
            'invoice_no' => 'INV-TEST-004',
            'customer_id' => $customer->id,
            'status' => OrderStatus::PARTIALLY_SHIPPED,
            'subtotal' => 7_000,
            'discount_amount' => 100,
            'tax_amount' => 759,
            'grand_total' => 7_659,
            'refunded_amount' => 0,
            'max_refundable' => 7_659,
            'created_by' => $user->id,
        ]);

        $item = OrderItem::create([
            'order_id' => $order->id,
            'warehouse_id' => $warehouse->id,
            'product_id' => $product->id,
            'unit_price' => 1_000,
            'qty_ordered' => 7,
            'qty_shipped' => 7,
            'qty_cancelled' => 0,
            'qty_refunded' => 0,
            'allocated_discount' => 100,
        ]);

        for ($i = 0; $i < 7; $i++) {
            $this->postJson("/api/orders/{$order->id}/refund", [
                'items' => [
                    ['order_item_id' => $item->id, 'qty' => 1],
                ],
            ])->assertOk();
        }

        $this->assertSame(7_659, $order->fresh()->refunded_amount);
        $this->assertSame(0, $order->fresh()->remainingRefundable());
    }
}
