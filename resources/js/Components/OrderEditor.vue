<template>
  <form @submit.prevent="submit(true)" novalidate class="space-y-4">
    <div v-if="generalError" role="alert" class="rounded-xl border border-accent-rose/30 bg-accent-rose/10 px-3 py-2 text-xs text-accent-rose">{{ generalError }}</div>

    <!-- Customer -->
    <fieldset class="space-y-3">
      <legend class="text-[11px] font-semibold text-nexus-500 uppercase tracking-wider mb-2">{{ $t('orderEditor.customer') }}</legend>
      <div>
        <label :for="id('name')" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('chat.customerName') }} *</label>
        <input :id="id('name')" v-model="form.customer_name" type="text" autocomplete="off" :class="inputClass('customer_name')" />
        <p v-if="form.errors.customer_name" class="text-accent-rose text-[11px] mt-1">{{ form.errors.customer_name }}</p>
      </div>
      <div>
        <label :for="id('phone')" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('chat.phone') }} *</label>
        <input :id="id('phone')" v-model="form.customer_phone" type="tel" inputmode="tel" :class="inputClass('customer_phone')" />
        <p v-if="form.errors.customer_phone" class="text-accent-rose text-[11px] mt-1">{{ form.errors.customer_phone }}</p>
      </div>
      <div class="grid grid-cols-2 gap-3">
        <div>
          <label class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('chat.city') }} *</label>
          <CitySelect v-model="form.shipping_city" :input-class="inputClass('shipping_city')" />
          <p v-if="form.errors.shipping_city" class="text-accent-rose text-[11px] mt-1">{{ form.errors.shipping_city }}</p>
        </div>
        <div>
          <label :for="id('hood')" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('chat.neighborhood') }}</label>
          <input :id="id('hood')" v-model="form.shipping_neighborhood" type="text" :class="inputClass('shipping_neighborhood')" />
        </div>
      </div>
      <div>
        <label :for="id('street')" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('chat.address') }} *</label>
        <input :id="id('street')" v-model="form.shipping_street" type="text" :class="inputClass('shipping_street')" />
        <p v-if="form.errors.shipping_street" class="text-accent-rose text-[11px] mt-1">{{ form.errors.shipping_street }}</p>
      </div>
      <div>
        <label :for="id('notes')" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('chat.shippingNotes') }}</label>
        <textarea :id="id('notes')" v-model="form.shipping_notes" rows="2" :class="[inputClass('shipping_notes'), 'resize-none py-2 text-sm']"></textarea>
      </div>
    </fieldset>

    <!-- Items -->
    <fieldset class="space-y-3 pt-3 border-t border-white/[0.04]">
      <legend class="text-[11px] font-semibold text-nexus-500 uppercase tracking-wider mb-2">{{ $t('orderEditor.items') }}</legend>
      <div v-for="(line, i) in lines" :key="line.key" class="rounded-xl border border-white/[0.06] bg-white/[0.02] p-3 space-y-2">
        <div class="flex items-start gap-2">
          <div class="flex-1 space-y-2">
            <label :for="id('product-' + i)" class="sr-only">{{ $t('chat.product') }}</label>
            <select :id="id('product-' + i)" v-model="line.product_id" @change="onProduct(line)" :class="inputClass(`items.${i}.product_id`)">
              <option value="">{{ $t('orderEditor.customItem') }}</option>
              <option v-for="p in catalog" :key="p.id" :value="p.id">{{ p.name }} · {{ money(p.price) }}{{ p.track_stock && !p.variants.length ? ' · ' + $t('orderEditor.available', { n: p.available }) : '' }}</option>
            </select>
            <select v-if="productOf(line)?.variants?.length" v-model="line.variant_id" @change="onVariant(line)" :aria-label="$t('orderEditor.option')" :class="inputClass(`items.${i}.variant_id`)">
              <option value="">{{ $t('orderEditor.chooseOption') }}</option>
              <option v-for="v in productOf(line).variants" :key="v.id" :value="v.id">{{ v.name }} · {{ money(v.price ?? productOf(line).price) }}{{ productOf(line).track_stock ? ' · ' + $t('orderEditor.available', { n: v.available }) : '' }}</option>
            </select>
            <input v-if="!line.product_id" v-model="line.name" type="text" :placeholder="$t('chat.productName')" :aria-label="$t('chat.productName')" :class="inputClass(`items.${i}.name`)" />
          </div>
          <button v-if="lines.length > 1" type="button" @click="removeLine(i)" class="p-2 text-nexus-500 hover:text-accent-rose rounded-lg" :aria-label="$t('orderEditor.removeItem')">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
          </button>
        </div>
        <div class="grid grid-cols-2 gap-2">
          <div>
            <label :for="id('qty-' + i)" class="block text-[11px] text-nexus-500 mb-1">{{ $t('chat.qty') }}</label>
            <input :id="id('qty-' + i)" v-model.number="line.qty" type="number" min="1" max="10000" :class="inputClass(`items.${i}.qty`)" />
          </div>
          <div>
            <label :for="id('price-' + i)" class="block text-[11px] text-nexus-500 mb-1">{{ $t('orderEditor.unitPrice') }}</label>
            <input :id="id('price-' + i)" v-model="line.price" type="number" min="0" step="0.01" :class="inputClass(`items.${i}.price`)" />
          </div>
        </div>
        <p v-if="stockWarning(line)" class="text-[11px] text-accent-amber">{{ stockWarning(line) }}</p>
        <p v-for="msg in lineErrors(i)" :key="msg" class="text-[11px] text-accent-rose">{{ msg }}</p>
      </div>
      <button type="button" @click="addLine" class="text-xs font-medium text-nexus-300 hover:text-nexus-100">+ {{ $t('orderEditor.addItem') }}</button>
    </fieldset>

    <!-- Payment, shipping, coupon -->
    <fieldset class="grid grid-cols-2 gap-3 pt-3 border-t border-white/[0.04]">
      <legend class="sr-only">{{ $t('orderEditor.paymentAndShipping') }}</legend>
      <div>
        <label :for="id('pay')" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('chat.payment') }}</label>
        <select :id="id('pay')" v-model="form.payment_method" :class="inputClass('payment_method')">
          <option value="cod">{{ $t('paymentMethods.cod') }}</option>
          <option value="bank_transfer">{{ $t('paymentMethods.bank_transfer') }}</option>
          <option value="online">{{ $t('paymentMethods.online') }}</option>
        </select>
      </div>
      <div>
        <label :for="id('ship')" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('chat.shipping') }}</label>
        <input :id="id('ship')" v-model="form.shipping_cost" type="number" min="0" step="0.01" :class="inputClass('shipping_cost')" />
      </div>
      <div v-if="couponsEnabled" class="col-span-2">
        <label :for="id('coupon')" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('orderEditor.coupon') }}</label>
        <input :id="id('coupon')" v-model="form.coupon_code" type="text" autocomplete="off" class="uppercase" :class="inputClass('coupon_code')" />
        <p v-if="form.errors.coupon_code" class="text-accent-rose text-[11px] mt-1">{{ form.errors.coupon_code }}</p>
      </div>
      <div class="col-span-2">
        <label :for="id('internal')" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('orderEditor.internalNotes') }}</label>
        <textarea :id="id('internal')" v-model="form.internal_notes" rows="2" :class="[inputClass('internal_notes'), 'resize-none py-2 text-sm']"></textarea>
      </div>
    </fieldset>

    <div class="pt-3 border-t border-white/[0.04] space-y-3">
      <div class="flex justify-between items-baseline">
        <span class="text-sm text-nexus-500">{{ $t('orderEditor.estimatedTotal') }}</span>
        <span class="font-bold text-xl text-nexus-100">{{ money(estimate) }}</span>
      </div>
      <p class="text-[11px] text-nexus-600">{{ $t('orderEditor.totalNote') }}</p>
      <div class="flex gap-2">
        <button v-if="allowDraft" type="button" @click="submit(false)" :disabled="form.processing" class="btn-secondary flex-1 text-sm">{{ $t('orderEditor.saveDraft') }}</button>
        <button type="submit" :disabled="form.processing" class="btn-primary flex-1 text-sm">{{ form.processing ? $t('common.processing') : (submitLabel || $t('orderEditor.confirmOrder')) }}</button>
      </div>
    </div>
  </form>
</template>

<script setup>
import { computed, reactive } from 'vue';
import { useForm, usePage } from '@inertiajs/vue3';
import CitySelect from '@/Components/CitySelect.vue';
import { formatMoney } from '@/lib/money.js';
import { useI18n } from '@/i18n/index.js';

const props = defineProps({
  catalog: { type: Array, default: () => [] },
  initial: { type: Object, default: () => ({}) },
  action: { type: String, required: true },
  method: { type: String, default: 'post' },
  extra: { type: Object, default: () => ({}) },
  couponsEnabled: { type: Boolean, default: false },
  allowDraft: { type: Boolean, default: true },
  submitLabel: { type: String, default: '' },
});
const emit = defineEmits(['done']);

const { t } = useI18n();
const page = usePage();
const currency = computed(() => page.props.auth?.merchant?.currency || 'EUR');
const uid = Math.random().toString(36).slice(2, 8);
const id = (name) => `oe-${uid}-${name}`;
const money = (v) => formatMoney(v, currency.value);

let nextKey = 0;
function makeLine(item = {}) {
  return reactive({
    key: nextKey++,
    product_id: item.product_id || '',
    variant_id: item.variant_id || '',
    name: item.product_id ? '' : (item.name || ''),
    qty: item.qty || item.quantity || 1,
    price: item.price ?? item.unit_price ?? '',
  });
}

const lines = reactive((props.initial.items?.length ? props.initial.items : [{}]).map(makeLine));

const form = useForm({
  customer_name: props.initial.customer_name || '',
  customer_phone: props.initial.customer_phone || '',
  shipping_city: props.initial.shipping_city || '',
  shipping_neighborhood: props.initial.shipping_neighborhood || '',
  shipping_street: props.initial.shipping_street || '',
  shipping_notes: props.initial.shipping_notes || '',
  payment_method: props.initial.payment_method || 'cod',
  shipping_cost: props.initial.shipping_cost ?? 0,
  coupon_code: props.initial.coupon_code || '',
  internal_notes: props.initial.internal_notes || '',
});

function productOf(line) {
  return props.catalog.find((p) => p.id === line.product_id) || null;
}
function variantOf(line) {
  return productOf(line)?.variants?.find((v) => v.id === line.variant_id) || null;
}
function onProduct(line) {
  line.variant_id = '';
  const p = productOf(line);
  line.price = p ? p.price : '';
  if (p) line.name = '';
}
function onVariant(line) {
  const p = productOf(line);
  const v = variantOf(line);
  line.price = v?.price ?? p?.price ?? '';
}
function addLine() {
  lines.push(makeLine());
}
function removeLine(i) {
  lines.splice(i, 1);
}

function stockWarning(line) {
  const p = productOf(line);
  if (!p || !p.track_stock) return '';
  if (p.variants.length && !line.variant_id) return t('orderEditor.pickOption');
  const available = p.variants.length ? variantOf(line)?.available ?? 0 : p.available;
  return Number(line.qty) > available ? t('orderEditor.notEnough', { n: available }) : '';
}

function lineErrors(i) {
  return ['product_id', 'variant_id', 'name', 'qty', 'price']
    .map((f) => form.errors[`items.${i}.${f}`])
    .filter(Boolean);
}

const generalError = computed(() => form.errors.items || form.errors.limit || form.errors.order || form.errors.variants || '');

const estimate = computed(() => {
  const subtotal = lines.reduce((sum, l) => sum + (Number(l.qty) || 0) * (Number(l.price) || 0), 0);
  return subtotal + (Number(form.shipping_cost) || 0);
});

function inputClass(field) {
  return ['input-premium', form.errors[field] ? 'border-accent-rose/50' : ''];
}

function submit(confirm) {
  form
    .transform((data) => ({
      ...data,
      ...props.extra,
      coupon_code: data.coupon_code ? data.coupon_code.trim() : null,
      confirm,
      items: lines.map((l) => ({
        product_id: l.product_id || null,
        variant_id: l.variant_id || null,
        name: l.product_id ? null : l.name,
        qty: l.qty,
        price: l.price === '' ? null : l.price,
      })),
    }))
    [props.method](props.action, {
      preserveScroll: true,
      onSuccess: () => emit('done'),
    });
}
</script>
