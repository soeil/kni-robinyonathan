<template>
    <div class="space-y-6">
        <div class="flex items-center justify-between">
            <div>
                <router-link to="/orders" class="text-sm text-slate-500 hover:text-slate-800">
                    &larr; Kembali ke Daftar Order
                </router-link>
                <h1 class="mt-1 text-xl font-semibold text-slate-900">
                    Detail Order {{ order?.invoice_no }}
                </h1>
            </div>

            <div v-if="order" class="flex items-center gap-3">
                <StatusBadge :status="order.status" />
                <button
                    type="button"
                    class="rounded border border-slate-300 bg-white px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-50"
                    @click="openRefundModal"
                >
                    Partial Refund
                </button>
                <button
                    v-if="order.status === 'partially_shipped'"
                    type="button"
                    class="rounded border border-slate-300 bg-white px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-50"
                    @click="openCancelModal"
                >
                    Batalkan Sisa Item
                </button>
            </div>
        </div>

        <div v-if="error" class="rounded border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700">
            {{ error }}
        </div>

        <div v-if="order" class="grid grid-cols-1 gap-4 rounded-lg border border-slate-200 bg-white p-4 sm:grid-cols-4">
            <div>
                <div class="text-xs text-slate-500">Customer</div>
                <div class="font-medium">{{ order.customer?.name }}</div>
            </div>
            <div>
                <div class="text-xs text-slate-500">Grand Total</div>
                <div class="font-medium">{{ formatRupiah(order.grand_total) }}</div>
            </div>
            <div>
                <div class="text-xs text-slate-500">Total Refunded</div>
                <div class="font-medium">{{ formatRupiah(order.refunded_amount) }}</div>
            </div>
            <div>
                <div class="text-xs text-slate-500">Sisa Credit Limit Customer</div>
                <div class="font-medium">
                    {{ formatRupiah((order.customer?.credit_limit || 0) - (order.customer?.credit_used || 0)) }}
                </div>
            </div>
        </div>

        <AppTable v-if="order" :columns="itemColumns" :rows="order.items || []">
            <template #cell-product="{ row }">
                <div class="font-medium">{{ row.product?.name }}</div>
                <div class="text-xs text-slate-500">{{ row.product?.sku }}</div>
            </template>
            <template #cell-warehouse="{ row }">
                {{ row.warehouse?.code }}
            </template>
            <template #cell-unit_price="{ row }">
                {{ formatRupiah(row.unit_price) }}
            </template>
            <template #cell-unshipped="{ row }">
                {{ Math.max(0, row.qty_ordered - row.qty_shipped - row.qty_cancelled) }}
            </template>
        </AppTable>

        <AppModal :open="refundModalOpen" title="Proses Partial Refund" @close="refundModalOpen = false">
            <div class="space-y-3">
                <div
                    v-for="item in refundForm"
                    :key="item.order_item_id"
                    class="flex items-center justify-between border-b border-slate-100 pb-2 text-sm"
                >
                    <div>
                        <div class="font-medium">{{ item.name }}</div>
                        <div class="text-xs text-slate-500">Maks refund: {{ item.maxQty }}</div>
                    </div>
                    <input
                        v-model.number="item.qty"
                        type="number"
                        min="0"
                        :max="item.maxQty"
                        class="w-20 rounded border border-slate-300 px-2 py-1 text-right text-sm"
                    />
                </div>
            </div>

            <template #footer>
                <button
                    type="button"
                    class="rounded border border-slate-300 px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-50"
                    @click="refundModalOpen = false"
                >
                    Batal
                </button>
                <button
                    type="button"
                    :disabled="loading"
                    class="rounded bg-slate-900 px-3 py-1.5 text-sm font-medium text-white hover:bg-slate-800 disabled:opacity-50"
                    @click="submitRefund"
                >
                    {{ loading ? 'Memproses...' : 'Konfirmasi Refund' }}
                </button>
            </template>
        </AppModal>

        <AppModal :open="cancelModalOpen" title="Batalkan Sisa Item" @close="cancelModalOpen = false">
            <p class="text-sm text-slate-600">
                Batalkan semua item yang belum dikirim? Stok reserved akan dikembalikan ke gudang asal
                dan sisa credit limit pelanggan dipulihkan.
            </p>

            <template #footer>
                <button
                    type="button"
                    class="rounded border border-slate-300 px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-50"
                    @click="cancelModalOpen = false"
                >
                    Batal
                </button>
                <button
                    type="button"
                    :disabled="loading"
                    class="rounded bg-slate-900 px-3 py-1.5 text-sm font-medium text-white hover:bg-slate-800 disabled:opacity-50"
                    @click="submitCancelRemaining"
                >
                    {{ loading ? 'Memproses...' : 'Konfirmasi Pembatalan' }}
                </button>
            </template>
        </AppModal>
    </div>
</template>

<script setup>
import { onMounted, ref } from 'vue';
import { useRoute } from 'vue-router';
import AppModal from '../components/AppModal.vue';
import AppTable from '../components/AppTable.vue';
import StatusBadge from '../components/StatusBadge.vue';
import { useApi } from '../composables/useApi';

const route = useRoute();
const { loading, error, request } = useApi();

const order = ref(null);
const refundModalOpen = ref(false);
const refundForm = ref([]);
const cancelModalOpen = ref(false);
const cancelIdempotencyKey = ref('');

const itemColumns = [
    { key: 'product', label: 'Produk' },
    { key: 'warehouse', label: 'Gudang' },
    { key: 'unit_price', label: 'Harga Satuan' },
    { key: 'qty_ordered', label: 'Ordered' },
    { key: 'qty_shipped', label: 'Shipped' },
    { key: 'unshipped', label: 'Unshipped' },
    { key: 'qty_refunded', label: 'Refunded' },
];

function formatRupiah(value) {
    return new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        maximumFractionDigits: 0,
    }).format(value || 0);
}

async function fetchOrder() {
    const res = await request(`/orders/${route.params.id}`);
    order.value = res.data;
}

function openRefundModal() {
    refundForm.value = (order.value?.items || [])
        .map((item) => ({
            order_item_id: item.id,
            name: item.product?.name,
            maxQty: Math.max(0, item.qty_shipped - item.qty_refunded),
            qty: 0,
        }))
        .filter((item) => item.maxQty > 0);
    refundModalOpen.value = true;
}

async function submitRefund() {
    const items = refundForm.value
        .filter((item) => item.qty > 0)
        .map(({ order_item_id, qty }) => ({ order_item_id, qty }));

    if (items.length === 0) return;

    await request(`/orders/${order.value.id}/refund`, {
        method: 'POST',
        body: JSON.stringify({ items }),
    });

    refundModalOpen.value = false;
    await fetchOrder();
}

function openCancelModal() {
    cancelIdempotencyKey.value = globalThis.crypto?.randomUUID?.() ?? `${Date.now()}-${Math.random()}`;
    cancelModalOpen.value = true;
}

async function submitCancelRemaining() {
    await request(`/orders/${order.value.id}/cancel-remaining`, {
        method: 'POST',
        body: JSON.stringify({ idempotency_key: cancelIdempotencyKey.value }),
    });

    cancelModalOpen.value = false;
    await fetchOrder();
}

onMounted(fetchOrder);
</script>
