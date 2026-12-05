<template>
  <AuthenticatedLayout :title="$t('delivery.title')">
    <div class="space-y-8 animate-fade-in">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 class="text-2xl font-bold text-nexus-100">{{ $t('delivery.title') }}</h2>
          <p class="text-nexus-500 text-sm mt-1">{{ $t('delivery.subtitle') }}</p>
        </div>
        <button @click="openCourier()" class="btn-primary text-sm">+ {{ $t('delivery.addCourier') }}</button>
      </div>

      <!-- Couriers -->
      <section aria-labelledby="couriers-heading">
        <h3 id="couriers-heading" class="text-sm font-semibold text-nexus-300 mb-3">{{ $t('delivery.couriers') }}</h3>
        <div v-if="!couriers.length" class="glass rounded-2xl p-8 text-center text-sm text-nexus-500">{{ $t('delivery.noCouriers') }}</div>
        <div v-else class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
          <article v-for="c in couriers" :key="c.id" class="glass rounded-2xl p-5" :class="!c.is_active && 'opacity-60'">
            <div class="flex items-start justify-between gap-3">
              <div class="min-w-0">
                <h4 class="text-base font-semibold text-nexus-100 truncate">{{ c.name }}</h4>
                <p class="text-xs text-nexus-500">{{ c.phone || '—' }}<span v-if="c.fee_per_parcel !== null"> · {{ $t('delivery.feeEach', { amount: money(c.fee_per_parcel) }) }}</span></p>
              </div>
              <span v-if="!c.is_active" class="text-[10px] uppercase font-bold text-nexus-500">{{ $t('delivery.inactive') }}</span>
            </div>
            <dl class="grid grid-cols-2 gap-3 mt-4">
              <div class="rounded-xl bg-white/[0.03] p-3">
                <dt class="text-[11px] text-nexus-500">{{ $t('delivery.inTransit') }}</dt>
                <dd class="text-lg font-bold text-nexus-100">{{ c.in_transit }}</dd>
              </div>
              <div class="rounded-xl bg-white/[0.03] p-3">
                <dt class="text-[11px] text-nexus-500">{{ $t('delivery.owes') }}</dt>
                <dd class="text-lg font-bold" :class="c.owed_amount > 0 ? 'text-accent-amber' : 'text-nexus-100'">{{ money(c.owed_amount) }}</dd>
                <dd class="text-[11px] text-nexus-500">{{ $t('delivery.ordersCount', { n: c.owed_count }) }}</dd>
              </div>
            </dl>
            <div class="flex gap-2 mt-4">
              <button @click="openCourier(c)" class="btn-secondary text-xs py-1.5 px-3">{{ $t('common.edit') }}</button>
              <button v-if="canReconcile && c.owed_count" @click="startSettlement(c.id)" class="btn-primary text-xs py-1.5 px-3">{{ $t('delivery.recordPayment') }}</button>
              <button @click="courierToDelete = c" class="ml-auto text-xs text-nexus-500 hover:text-accent-rose">{{ $t('common.delete') }}</button>
            </div>
          </article>
        </div>
      </section>

      <!-- Cash on delivery reconciliation -->
      <section v-if="canReconcile" aria-labelledby="cod-heading" class="space-y-4">
        <div>
          <h3 id="cod-heading" class="text-sm font-semibold text-nexus-300">{{ $t('delivery.codTitle') }}</h3>
          <p class="text-xs text-nexus-500 mt-1">{{ $t('delivery.codHelp') }}</p>
        </div>

        <div v-if="!unsettled.length" class="glass rounded-2xl p-6 text-sm text-nexus-500">{{ $t('delivery.nothingOwed') }}</div>

        <form v-else @submit.prevent="submitSettlement" class="glass rounded-2xl overflow-hidden">
          <div class="p-5 border-b border-white/[0.04] flex flex-wrap items-end gap-3">
            <div>
              <label for="settle-courier" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('delivery.courier') }}</label>
              <select id="settle-courier" v-model="settle.courier_id" @change="selectAllFor" class="input-premium text-sm min-w-[12rem]">
                <option v-for="c in couriersOwing" :key="c.id" :value="c.id">{{ c.name }}</option>
              </select>
            </div>
          </div>
          <div class="overflow-x-auto">
            <table class="w-full text-sm min-w-[600px]">
              <thead>
                <tr class="text-xs text-nexus-600 uppercase tracking-wider">
                  <th scope="col" class="px-5 py-3 text-left w-10"><input type="checkbox" :checked="allSelected" @change="toggleAll" :aria-label="$t('delivery.selectAll')" class="rounded" /></th>
                  <th scope="col" class="px-5 py-3 text-left">{{ $t('orders.order') }}</th>
                  <th scope="col" class="px-5 py-3 text-left">{{ $t('orders.customer') }}</th>
                  <th scope="col" class="px-5 py-3 text-left">{{ $t('delivery.deliveredOn') }}</th>
                  <th scope="col" class="px-5 py-3 text-right">{{ $t('delivery.cod') }}</th>
                  <th scope="col" class="px-5 py-3 text-right">{{ $t('delivery.fee') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-white/[0.04]">
                <tr v-for="o in ordersForCourier" :key="o.id">
                  <td class="px-5 py-2.5"><input v-model="settle.order_ids" :value="o.id" type="checkbox" class="rounded" :aria-label="o.order_number" /></td>
                  <td class="px-5 py-2.5 font-mono text-xs"><Link :href="`/orders/${o.id}`" class="text-nexus-300 hover:underline">{{ o.order_number }}</Link></td>
                  <td class="px-5 py-2.5 text-nexus-300">{{ o.customer_name }}</td>
                  <td class="px-5 py-2.5 text-nexus-500 text-xs">{{ formatDate(o.delivered_at) }}</td>
                  <td class="px-5 py-2.5 text-right text-nexus-200">{{ money(o.total) }}</td>
                  <td class="px-5 py-2.5 text-right text-nexus-500">{{ o.courier_fee !== null ? money(o.courier_fee) : '—' }}</td>
                </tr>
              </tbody>
            </table>
          </div>
          <div class="p-5 border-t border-white/[0.04] grid grid-cols-1 md:grid-cols-5 gap-3 items-end">
            <dl class="md:col-span-5 flex flex-wrap gap-6 text-sm">
              <div><dt class="text-xs text-nexus-500">{{ $t('delivery.expected') }}</dt><dd class="font-semibold text-nexus-100">{{ money(expected) }}</dd></div>
              <div><dt class="text-xs text-nexus-500">{{ $t('delivery.lessFees') }}</dt><dd class="font-semibold text-nexus-100">{{ money(Number(settle.fees_amount) || 0) }}</dd></div>
              <div><dt class="text-xs text-nexus-500">{{ $t('delivery.shouldReceive') }}</dt><dd class="font-semibold text-nexus-100">{{ money(expected - (Number(settle.fees_amount) || 0)) }}</dd></div>
              <div><dt class="text-xs text-nexus-500">{{ $t('delivery.difference') }}</dt><dd class="font-semibold" :class="differenceClass(difference)">{{ money(difference) }}</dd></div>
            </dl>
            <div>
              <label for="settle-received" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('delivery.received') }} *</label>
              <input id="settle-received" v-model="settle.received_amount" type="number" min="0" step="0.01" class="input-premium text-sm" />
            </div>
            <div>
              <label for="settle-fees" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('delivery.fees') }}</label>
              <input id="settle-fees" v-model="settle.fees_amount" type="number" min="0" step="0.01" class="input-premium text-sm" />
            </div>
            <div>
              <label for="settle-date" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('delivery.date') }} *</label>
              <input id="settle-date" v-model="settle.settled_on" type="date" :max="today" class="input-premium text-sm" />
            </div>
            <div>
              <label for="settle-ref" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('delivery.reference') }}</label>
              <input id="settle-ref" v-model="settle.reference" type="text" maxlength="100" class="input-premium text-sm" />
            </div>
            <button type="submit" :disabled="settle.processing || !settle.order_ids.length || settle.received_amount === ''" class="btn-primary text-sm">{{ $t('delivery.saveSettlement') }}</button>
            <p v-for="(msg, key) in settle.errors" :key="key" class="md:col-span-5 text-xs text-accent-rose">{{ msg }}</p>
          </div>
        </form>

        <div v-if="settlements.length" class="glass rounded-2xl overflow-hidden">
          <h4 class="px-5 pt-4 text-sm font-semibold text-nexus-300">{{ $t('delivery.history') }}</h4>
          <div class="overflow-x-auto">
            <table class="w-full text-sm min-w-[640px]">
              <thead>
                <tr class="text-xs text-nexus-600 uppercase tracking-wider">
                  <th scope="col" class="px-5 py-3 text-left">{{ $t('delivery.date') }}</th>
                  <th scope="col" class="px-5 py-3 text-left">{{ $t('delivery.courier') }}</th>
                  <th scope="col" class="px-5 py-3 text-left">{{ $t('delivery.reference') }}</th>
                  <th scope="col" class="px-5 py-3 text-right">{{ $t('delivery.orders') }}</th>
                  <th scope="col" class="px-5 py-3 text-right">{{ $t('delivery.expected') }}</th>
                  <th scope="col" class="px-5 py-3 text-right">{{ $t('delivery.fees') }}</th>
                  <th scope="col" class="px-5 py-3 text-right">{{ $t('delivery.received') }}</th>
                  <th scope="col" class="px-5 py-3 text-right">{{ $t('delivery.difference') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-white/[0.04]">
                <tr v-for="s in settlements" :key="s.id">
                  <td class="px-5 py-2.5 text-nexus-300">{{ formatDate(s.settled_on) }}</td>
                  <td class="px-5 py-2.5 text-nexus-300">{{ s.courier?.name }}</td>
                  <td class="px-5 py-2.5 text-nexus-500">{{ s.reference || '—' }}</td>
                  <td class="px-5 py-2.5 text-right text-nexus-300" :title="s.orders.map((o) => o.order_number).join(', ')">{{ s.order_count }}</td>
                  <td class="px-5 py-2.5 text-right text-nexus-300">{{ money(s.expected_amount) }}</td>
                  <td class="px-5 py-2.5 text-right text-nexus-500">{{ money(s.fees_amount) }}</td>
                  <td class="px-5 py-2.5 text-right text-nexus-200">{{ money(s.received_amount) }}</td>
                  <td class="px-5 py-2.5 text-right font-semibold" :class="differenceClass(Number(s.difference))">{{ money(s.difference) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </section>
      <section v-else class="glass rounded-2xl p-5 text-sm text-nexus-400">
        {{ $t('delivery.codLocked') }} <Link href="/subscription" class="underline text-nexus-200">{{ $t('delivery.seePlans') }}</Link>
      </section>
    </div>

    <!-- Courier modal -->
    <div v-if="courierModal" class="fixed inset-0 z-[100] flex items-center justify-center p-4" role="dialog" aria-modal="true" aria-labelledby="courier-title" @keydown.esc="courierModal = false">
      <div class="absolute inset-0 bg-black/60" @click="courierModal = false" aria-hidden="true"></div>
      <form @submit.prevent="saveCourier" novalidate class="relative w-full max-w-md glass-strong border border-white/10 rounded-2xl p-6 space-y-4">
        <h3 id="courier-title" class="text-base font-bold text-nexus-100">{{ courierForm.id ? $t('delivery.editCourier') : $t('delivery.addCourier') }}</h3>
        <div>
          <label for="c-name" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('delivery.name') }} *</label>
          <input id="c-name" v-model="courierForm.name" type="text" maxlength="100" class="input-premium" />
          <p v-if="courierForm.errors.name" class="text-[11px] text-accent-rose mt-1">{{ courierForm.errors.name }}</p>
        </div>
        <div class="grid grid-cols-2 gap-3">
          <div>
            <label for="c-phone" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('chat.phone') }}</label>
            <input id="c-phone" v-model="courierForm.phone" type="tel" class="input-premium" />
            <p v-if="courierForm.errors.phone" class="text-[11px] text-accent-rose mt-1">{{ courierForm.errors.phone }}</p>
          </div>
          <div>
            <label for="c-fee" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('delivery.feePerParcel') }}</label>
            <input id="c-fee" v-model="courierForm.fee_per_parcel" type="number" min="0" step="0.01" class="input-premium" />
          </div>
        </div>
        <div>
          <label for="c-url" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('delivery.trackingUrl') }}</label>
          <input id="c-url" v-model="courierForm.tracking_url" type="url" placeholder="https://courier.example/track?n={tracking}" class="input-premium" />
          <p class="text-[11px] mt-1" :class="courierForm.errors.tracking_url ? 'text-accent-rose' : 'text-nexus-600'">{{ courierForm.errors.tracking_url || $t('delivery.trackingUrlHelp') }}</p>
        </div>
        <div>
          <label for="c-notes" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('delivery.notes') }}</label>
          <textarea id="c-notes" v-model="courierForm.notes" rows="2" class="input-premium resize-none"></textarea>
        </div>
        <label class="flex items-center gap-2 text-sm text-nexus-300"><input v-model="courierForm.is_active" type="checkbox" class="rounded" /> {{ $t('delivery.active') }}</label>
        <div class="flex justify-end gap-2">
          <button type="button" class="btn-secondary text-sm" @click="courierModal = false">{{ $t('common.cancel') }}</button>
          <button type="submit" class="btn-primary text-sm" :disabled="courierForm.processing">{{ $t('common.save') }}</button>
        </div>
      </form>
    </div>

    <ConfirmModal
      :show="!!courierToDelete"
      :title="$t('delivery.removeTitle')"
      :message="$t('delivery.removeBody', { name: courierToDelete?.name || '' })"
      @close="courierToDelete = null"
      @confirm="deleteCourier"
    />
  </AuthenticatedLayout>
</template>

<script setup>
import { computed, ref } from 'vue';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import { formatMoney } from '@/lib/money.js';

const props = defineProps({
  couriers: { type: Array, default: () => [] },
  unsettled: { type: Array, default: () => [] },
  settlements: { type: Array, default: () => [] },
  canReconcile: { type: Boolean, default: false },
});

const page = usePage();
const money = (v) => formatMoney(v, page.props.auth?.merchant?.currency || 'EUR');
const formatDate = (d) => (d ? new Date(d).toLocaleDateString(undefined, { day: '2-digit', month: 'short', year: 'numeric' }) : '');
const differenceClass = (d) => (Math.abs(d) < 0.005 ? 'text-accent-emerald' : d < 0 ? 'text-accent-rose' : 'text-accent-amber');
const today = new Date().toISOString().slice(0, 10);

// ─── Couriers ──────────────────────────────────────
const courierModal = ref(false);
const courierForm = useForm({ id: null, name: '', phone: '', fee_per_parcel: '', tracking_url: '', notes: '', is_active: true });
const courierToDelete = ref(null);

function openCourier(c = null) {
  courierForm.reset();
  courierForm.clearErrors();
  if (c) Object.assign(courierForm, { id: c.id, name: c.name, phone: c.phone || '', fee_per_parcel: c.fee_per_parcel ?? '', tracking_url: c.tracking_url || '', notes: c.notes || '', is_active: c.is_active });
  courierModal.value = true;
}

function saveCourier() {
  const options = { preserveScroll: true, onSuccess: () => { courierModal.value = false; } };
  const tx = courierForm.transform(({ id, ...d }) => ({ ...d, fee_per_parcel: d.fee_per_parcel === '' ? null : d.fee_per_parcel }));
  courierForm.id ? tx.put(`/couriers/${courierForm.id}`, options) : tx.post('/couriers', options);
}

function deleteCourier() {
  router.delete(`/couriers/${courierToDelete.value.id}`, { preserveScroll: true, onFinish: () => { courierToDelete.value = null; } });
}

// ─── Settlement ────────────────────────────────────
const couriersOwing = computed(() => {
  const ids = new Set(props.unsettled.map((o) => o.courier_id));
  return props.couriers.filter((c) => ids.has(c.id));
});

const settle = useForm({
  courier_id: couriersOwing.value[0]?.id ?? null,
  order_ids: [],
  received_amount: '',
  fees_amount: '',
  settled_on: today,
  reference: '',
  notes: '',
});

const ordersForCourier = computed(() => props.unsettled.filter((o) => o.courier_id === settle.courier_id));
const selected = computed(() => ordersForCourier.value.filter((o) => settle.order_ids.includes(o.id)));
const expected = computed(() => selected.value.reduce((s, o) => s + Number(o.total), 0));
const difference = computed(() => (Number(settle.received_amount) || 0) - (expected.value - (Number(settle.fees_amount) || 0)));
const allSelected = computed(() => ordersForCourier.value.length > 0 && selected.value.length === ordersForCourier.value.length);

function feesFor(orders) {
  return orders.reduce((s, o) => s + (Number(o.courier_fee) || 0), 0).toFixed(2);
}
function selectAllFor() {
  settle.order_ids = ordersForCourier.value.map((o) => o.id);
  settle.fees_amount = feesFor(ordersForCourier.value);
}
function toggleAll() {
  if (allSelected.value) settle.order_ids = [];
  else selectAllFor();
}
function startSettlement(courierId) {
  settle.courier_id = courierId;
  selectAllFor();
  document.getElementById('cod-heading')?.scrollIntoView({ behavior: 'smooth' });
}

selectAllFor();

function submitSettlement() {
  settle.post('/settlements', {
    preserveScroll: true,
    onSuccess: () => {
      settle.reset('order_ids', 'received_amount', 'reference', 'notes');
      settle.courier_id = couriersOwing.value[0]?.id ?? null;
      selectAllFor();
    },
  });
}
</script>
