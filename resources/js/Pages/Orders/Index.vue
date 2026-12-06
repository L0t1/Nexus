<template>
  <AuthenticatedLayout :title="$t('orders.title')">
    <div class="space-y-5 animate-fade-in">
      <div class="flex items-center justify-between">
        <div>
          <h2 class="text-2xl font-bold text-nexus-100">{{ $t('orders.title') }}</h2>
          <p class="text-nexus-500 text-sm mt-1">{{ $t('orders.subtitle') }}</p>
        </div>
        <div class="flex items-center gap-2">
          <a v-if="$page.props.auth?.user?.roles?.includes('admin')" href="/export/orders" class="btn-secondary flex items-center gap-2 text-sm"><svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75V16.5M16.5 12L12 16.5m0 0L7.5 12m4.5 4.5V3" /></svg> {{ $t('common.export') }}</a>
          <button @click="openManualOrder" class="btn-primary flex items-center gap-2 text-sm"><svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" /></svg> {{ $t('orders.newOrder') }}</button>
        </div>
      </div>

      <!-- Status tabs -->
      <div class="flex gap-1.5 p-1 rounded-xl bg-white/[0.02] border border-white/[0.04] w-full sm:w-fit max-w-full overflow-x-auto hide-scrollbar">
        <button v-for="f in statusFilters" :key="f.value" @click="setFilter(f.value)" :aria-pressed="activeFilter === f.value" :class="['px-3 py-1.5 rounded-lg text-xs font-medium transition-all whitespace-nowrap', activeFilter === f.value ? 'bg-nexus-500/15 text-nexus-300 shadow-sm' : 'text-nexus-600 hover:text-nexus-400']">{{ $t(f.label) }} <span class="opacity-60">{{ statusCounts[f.count || f.value] ?? 0 }}</span></button>
      </div>

      <form @submit.prevent="runSearch" role="search" class="max-w-sm">
        <label for="order-search" class="sr-only">{{ $t('orders.search') }}</label>
        <input id="order-search" v-model="search" type="search" :placeholder="$t('orders.search')" class="input-premium text-sm" />
      </form>

      <!-- Bulk actions -->
      <div v-if="selected.length" class="flex flex-wrap items-center gap-2 rounded-xl border border-nexus-500/20 bg-nexus-500/5 px-4 py-2.5" role="region" :aria-label="$t('orders.bulkActions')">
        <span class="text-sm text-nexus-300">{{ $t('orders.selectedCount', { n: selected.length }) }}</span>
        <label for="bulk-status" class="sr-only">{{ $t('orders.bulkMoveTo') }}</label>
        <select id="bulk-status" v-model="bulkStatus" class="input-premium text-sm !w-auto">
          <option value="" disabled>{{ $t('orders.bulkMoveTo') }}</option>
          <option v-for="s in bulkStatuses" :key="s" :value="s">{{ $t('statuses.' + s) }}</option>
        </select>
        <button type="button" class="btn-primary text-sm" :disabled="!bulkStatus || bulkBusy" @click="askBulk">{{ $t('orders.bulkApply') }}</button>
        <button type="button" class="text-xs text-nexus-500 hover:text-nexus-300 ml-auto" @click="selected = []">{{ $t('orders.clearSelection') }}</button>
      </div>

      <!-- Table -->
      <div class="glass-glow rounded-2xl overflow-hidden">
        <div class="overflow-x-auto">
          <table class="w-full table-premium min-w-[800px]">
          <thead>
            <tr>
              <th class="w-10"><input type="checkbox" class="rounded" :checked="allSelected" :indeterminate.prop="selected.length > 0 && !allSelected" @change="toggleAll" :aria-label="$t('orders.selectAll')" /></th>
              <th>{{ $t('orders.order') }}</th>
              <th>{{ $t('orders.customer') }}</th>
              <th>{{ $t('orders.city') }}</th>
              <th>{{ $t('orders.status') }}</th>
              <th>{{ $t('orders.payment') }}</th>
              <th class="text-right">{{ $t('orders.total') }}</th>
              <th class="text-right">{{ $t('orders.date') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="order in orders?.data" :key="order.id" class="cursor-pointer group" @click="router.visit(`/orders/${order.id}`)">
              <td @click.stop><input type="checkbox" class="rounded" :value="order.id" v-model="selected" :aria-label="$t('orders.selectOrder', { n: order.order_number })" /></td>
              <td>
                <div class="flex items-center gap-2">
                  <Link :href="`/orders/${order.id}`" @click.stop class="font-mono text-xs font-medium text-nexus-400 group-hover:text-nexus-300 transition-colors">{{ order.order_number }}</Link>
                  <div v-if="order.is_ai_generated" title="AI Generated" class="w-4 h-4 rounded-full bg-accent-violet/10 flex items-center justify-center">
                    <svg class="w-2.5 h-2.5 text-accent-violet" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M9.813 15.904L9 18.75l-.813-2.846a4.5 4.5 0 00-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 003.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 003.09 3.09L15.75 12" /></svg>
                  </div>
                </div>
              </td>
              <td>
                <div class="flex items-center gap-2.5">
                  <div class="w-8 h-8 rounded-lg bg-gradient-to-br from-nexus-500/15 to-accent-violet/15 flex items-center justify-center text-[10px] font-bold text-nexus-400">{{ order.customer_name?.[0] }}</div>
                  <div>
                    <div class="text-sm text-nexus-200 group-hover:text-nexus-100 transition-colors">{{ order.customer_name }}</div>
                    <div class="text-[10px] text-nexus-600">{{ order.customer_phone }}</div>
                  </div>
                </div>
              </td>
              <td class="text-sm text-nexus-400">{{ order.shipping_city || '—' }}</td>
              <td><StatusBadge :status="order.fulfillment_status" /></td>
              <td><StatusBadge :status="order.payment_status" /></td>
              <td class="text-right font-medium text-nexus-200">{{ money(order.total, order.currency) }}</td>
              <td class="text-right text-xs text-nexus-600">{{ formatDate(order.created_at) }}</td>
            </tr>
          </tbody>
          </table>
        </div>
        <div v-if="!orders?.data?.length" class="p-16 text-center">
          <div class="w-16 h-16 rounded-2xl bg-nexus-500/5 flex items-center justify-center mx-auto mb-4"><svg class="w-8 h-8 text-nexus-700" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 10.5V6a3.75 3.75 0 10-7.5 0v4.5m11.356-1.993l1.263 12c.07.665-.45 1.243-1.119 1.243H4.25a1.125 1.125 0 01-1.12-1.243l1.264-12A1.125 1.125 0 015.513 7.5h12.974c.576 0 1.059.435 1.119 1.007z" /></svg></div>
          <p class="text-nexus-600 text-sm">{{ $t('orders.noOrders') }}</p>
        </div>
        <nav v-if="orders?.links?.length > 3" class="px-6 py-4 border-t border-white/[0.04] flex flex-wrap items-center justify-center gap-1" :aria-label="$t('common.pagination')">
          <Link v-for="(link, i) in orders.links" :key="i" :href="link.url || '#'" preserve-scroll class="px-3 py-1.5 rounded-lg text-sm font-medium transition-colors" :class="[link.active ? 'bg-nexus-500/20 text-nexus-200' : 'text-nexus-500 hover:text-nexus-300', !link.url && 'pointer-events-none opacity-40']" v-html="link.label" />
        </nav>
      </div>

      <ConfirmModal :show="confirmBulk" :title="$t('orders.bulkCancelTitle')" :message="$t('orders.bulkCancelMessage', { n: selected.length })" @close="confirmBulk = false" @confirm="runBulk" />

      <!-- New order panel -->
      <div v-if="showOrderPanel" @click="showOrderPanel = false" class="fixed inset-0 bg-black/60 z-40" aria-hidden="true"></div>
      <Transition enter-active-class="transition ease-out duration-200" enter-from-class="opacity-0 translate-x-full" enter-to-class="opacity-100 translate-x-0" leave-active-class="transition ease-in duration-150" leave-from-class="opacity-100 translate-x-0" leave-to-class="opacity-0 translate-x-full">
        <div v-if="showOrderPanel" role="dialog" aria-modal="true" aria-labelledby="new-order-title" class="fixed inset-y-0 right-0 w-full sm:w-[28rem] z-50 glass-strong border-l border-white/[0.04] flex flex-col shadow-2xl" @keydown.esc="showOrderPanel = false">
          <div class="px-5 py-3.5 border-b border-white/[0.04] flex items-center justify-between bg-nexus-900/80 backdrop-blur-xl">
            <h3 id="new-order-title" class="text-sm font-semibold text-nexus-200">{{ $t('orders.newOrder') }}</h3>
            <button @click="showOrderPanel = false" class="text-nexus-600 hover:text-nexus-300 transition-colors" :aria-label="$t('common.close')"><svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg></button>
          </div>
          <div class="flex-1 overflow-y-auto p-5 bg-nexus-900/40">
            <OrderEditor :catalog="catalog" action="/orders" :coupons-enabled="couponsEnabled" @done="showOrderPanel = false" />
          </div>
        </div>
      </Transition>
    </div>
  </AuthenticatedLayout>
</template>

<script setup>
import { ref, computed, watch } from 'vue';
import { router, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import StatusBadge from '@/Components/StatusBadge.vue';
import OrderEditor from '@/Components/OrderEditor.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import { formatMoney } from '@/lib/money.js';

const props = defineProps({
  orders: { type: Object, default: () => ({ data: [] }) },
  statusCounts: { type: Object, default: () => ({}) },
  filters: { type: Object, default: () => ({}) },
  catalog: { type: Array, default: () => [] },
  couponsEnabled: { type: Boolean, default: false },
});

const activeFilter = ref(props.filters.status || '');
const search = ref(props.filters.search || '');
const statusFilters = [
  { label: 'orders.all', value: '', count: 'all' },
  { label: 'statuses.draft', value: 'draft' },
  { label: 'statuses.confirmed', value: 'confirmed' },
  { label: 'statuses.dispatched', value: 'dispatched' },
  { label: 'statuses.in_transit', value: 'in_transit' },
  { label: 'statuses.out_for_delivery', value: 'out_for_delivery' },
  { label: 'statuses.delivered', value: 'delivered' },
  { label: 'statuses.returned', value: 'returned' },
  { label: 'statuses.cancelled', value: 'cancelled' },
];

function setFilter(v) { activeFilter.value = v; router.get('/orders', { status: v || undefined, search: search.value || undefined }, { preserveState: true }); }
function runSearch() { router.get('/orders', { status: activeFilter.value || undefined, search: search.value || undefined }, { preserveState: true }); }
function formatDate(d) { return d ? new Date(d).toLocaleDateString(undefined, { day: '2-digit', month: 'short', year: 'numeric' }) : ''; }
function money(v, c) { return formatMoney(v, c || 'EUR'); }

// ─── Bulk status ──────────────────────────────────
// Each order moves through the same checks as on its own page; the server
// reports any it could not move.
const bulkStatuses = ['confirmed', 'dispatched', 'delivered', 'cancelled'];
const selected = ref([]);
const bulkStatus = ref('');
const bulkBusy = ref(false);
const confirmBulk = ref(false);
const pageIds = computed(() => (props.orders?.data || []).map((o) => o.id));
const allSelected = computed(() => pageIds.value.length > 0 && pageIds.value.every((id) => selected.value.includes(id)));
watch(pageIds, () => { selected.value = selected.value.filter((id) => pageIds.value.includes(id)); });
function toggleAll() { selected.value = allSelected.value ? [] : [...pageIds.value]; }
function askBulk() {
  if (bulkStatus.value === 'cancelled') confirmBulk.value = true;
  else runBulk();
}
function runBulk() {
  confirmBulk.value = false;
  bulkBusy.value = true;
  router.post('/orders/bulk-status', { order_ids: selected.value, fulfillment_status: bulkStatus.value }, {
    preserveScroll: true,
    onSuccess: () => { selected.value = []; bulkStatus.value = ''; },
    onFinish: () => { bulkBusy.value = false; },
  });
}

const showOrderPanel = ref(false);
function openManualOrder() { showOrderPanel.value = true; }
</script>
