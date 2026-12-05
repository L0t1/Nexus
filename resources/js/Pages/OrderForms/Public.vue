<template>
  <Head :title="`${form.title} · ${merchant.name}`" />
  <div class="min-h-screen bg-slate-50 text-slate-900" :style="{ '--accent': accent }">
    <header class="bg-white border-b border-slate-200">
      <div class="max-w-3xl mx-auto px-4 sm:px-6 py-5 flex items-center gap-3">
        <img v-if="merchant.logo_url" :src="merchant.logo_url" :alt="merchant.name" class="w-11 h-11 rounded-xl object-cover shrink-0" />
        <div v-else class="w-11 h-11 rounded-xl flex items-center justify-center text-white font-bold shrink-0 bg-[var(--accent)]" aria-hidden="true">{{ merchant.name?.[0] }}</div>
        <div class="min-w-0 flex-1">
          <p class="text-sm font-semibold truncate">{{ merchant.name }}</p>
          <p v-if="merchant.city" class="text-xs text-slate-500 truncate">{{ merchant.city }}</p>
        </div>
        <div class="flex rounded-lg border border-slate-200 overflow-hidden text-xs" role="group" :aria-label="$t('publicForm.language')">
          <button v-for="l in ['sq', 'en']" :key="l" type="button" @click="setLocale(l)" :aria-pressed="locale === l"
            class="px-2.5 py-1.5 font-medium uppercase" :class="locale === l ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100'">{{ l }}</button>
        </div>
      </div>
    </header>

    <main class="max-w-3xl mx-auto px-4 sm:px-6 py-8 space-y-8">
      <div>
        <h1 class="text-2xl sm:text-3xl font-bold tracking-tight">{{ form.title }}</h1>
        <p v-if="form.description" class="mt-2 text-slate-600 whitespace-pre-line">{{ form.description }}</p>
      </div>

      <div v-if="!products.length" class="rounded-2xl bg-white border border-slate-200 p-8 text-center text-slate-500">
        {{ $t('publicForm.noProducts') }}
      </div>

      <form v-else @submit.prevent="submit" novalidate class="space-y-8">
        <!-- Honeypot: hidden from people and assistive technology. -->
        <div class="absolute -left-[9999px] w-px h-px overflow-hidden" aria-hidden="true">
          <label for="website">Website</label>
          <input id="website" v-model="form_.website" type="text" name="website" tabindex="-1" autocomplete="off" />
        </div>

        <!-- Products -->
        <section aria-labelledby="pf-products">
          <h2 id="pf-products" class="text-lg font-semibold mb-3">1. {{ $t('publicForm.chooseProducts') }}</h2>
          <ul class="space-y-3">
            <li v-for="p in products" :key="p.id" class="rounded-2xl bg-white border p-4 flex gap-4 transition-colors"
              :class="productQty(p) > 0 ? 'border-[var(--accent)] ring-1 ring-[var(--accent)]' : 'border-slate-200'">
              <img v-if="p.image_url" :src="p.image_url" :alt="p.name" class="w-20 h-20 sm:w-24 sm:h-24 rounded-xl object-cover bg-slate-100 shrink-0" loading="lazy" />
              <div class="min-w-0 flex-1">
                <div class="flex items-start justify-between gap-3">
                  <h3 class="font-semibold leading-snug">{{ p.name }}</h3>
                  <p class="font-semibold whitespace-nowrap">{{ money(priceOf(p)) }}</p>
                </div>
                <p v-if="p.description" class="text-sm text-slate-500 mt-1 line-clamp-2">{{ p.description }}</p>
                <div class="mt-3 flex flex-wrap items-center gap-3">
                  <div v-if="p.has_variants">
                    <label :for="`v-${p.id}`" class="sr-only">{{ $t('publicForm.option') }}</label>
                    <select :id="`v-${p.id}`" v-model="chosenVariant[p.id]" class="rounded-lg border border-slate-300 bg-white text-sm py-1.5 pl-3 pr-8 text-slate-900 outline-none focus:border-[var(--accent)] focus:ring-2 focus:ring-[var(--accent)]/20">
                      <option v-for="v in p.variants" :key="v.id" :value="v.id">{{ v.name }}<template v-if="v.price !== p.price"> · {{ money(v.price) }}</template></option>
                    </select>
                  </div>
                  <div class="inline-flex items-center rounded-lg border border-slate-300 bg-white" role="group" :aria-label="$t('publicForm.quantityFor', { name: p.name })">
                    <button type="button" @click="step(p, -1)" :disabled="qtyOf(p) === 0" class="w-9 h-9 text-lg leading-none disabled:opacity-30" :aria-label="$t('publicForm.decrease')">−</button>
                    <span class="w-8 text-center text-sm font-semibold tabular-nums" aria-live="polite">{{ qtyOf(p) }}</span>
                    <button type="button" @click="step(p, 1)" :disabled="qtyOf(p) >= maxOf(p)" class="w-9 h-9 text-lg leading-none disabled:opacity-30" :aria-label="$t('publicForm.increase')">+</button>
                  </div>
                  <p v-if="maxOf(p) <= 5" class="text-xs text-amber-700">{{ $t('publicForm.onlyLeft', { n: maxOf(p) }) }}</p>
                </div>
              </div>
            </li>
          </ul>
        </section>

        <!-- Customer -->
        <section aria-labelledby="pf-details" class="rounded-2xl bg-white border border-slate-200 p-5 sm:p-6 space-y-4">
          <h2 id="pf-details" class="text-lg font-semibold">2. {{ $t('publicForm.yourDetails') }}</h2>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <Field id="pf-name" :label="$t('publicForm.name')" required :error="err('customer_name')">
              <input id="pf-name" v-model="form_.customer_name" type="text" autocomplete="name" maxlength="120" :class="input" :aria-invalid="!!err('customer_name')" />
            </Field>
            <Field id="pf-phone" :label="$t('publicForm.phone')" required :error="err('customer_phone')">
              <input id="pf-phone" v-model="form_.customer_phone" type="tel" autocomplete="tel" maxlength="30" :class="input" :aria-invalid="!!err('customer_phone')" />
            </Field>
            <Field v-if="form.ask_email" id="pf-email" :label="$t('publicForm.email')" :error="err('email')" class="sm:col-span-2">
              <input id="pf-email" v-model="form_.email" type="email" autocomplete="email" maxlength="190" :class="input" :aria-invalid="!!err('email')" />
            </Field>
            <Field id="pf-city" :label="$t('publicForm.city')" required :error="err('shipping_city')">
              <input id="pf-city" v-model="form_.shipping_city" type="text" autocomplete="address-level2" maxlength="120" :class="input" :aria-invalid="!!err('shipping_city')" />
            </Field>
            <Field id="pf-area" :label="$t('publicForm.neighborhood')" :error="err('shipping_neighborhood')">
              <input id="pf-area" v-model="form_.shipping_neighborhood" type="text" autocomplete="address-level3" maxlength="120" :class="input" />
            </Field>
            <Field id="pf-street" :label="$t('publicForm.street')" required :error="err('shipping_street')" class="sm:col-span-2">
              <input id="pf-street" v-model="form_.shipping_street" type="text" autocomplete="street-address" maxlength="300" :class="input" :aria-invalid="!!err('shipping_street')" />
            </Field>
            <Field id="pf-notes" :label="$t('publicForm.notes')" :error="err('shipping_notes')" class="sm:col-span-2">
              <textarea id="pf-notes" v-model="form_.shipping_notes" rows="2" maxlength="500" :class="input" :placeholder="$t('publicForm.notesPlaceholder')"></textarea>
            </Field>
          </div>
        </section>

        <!-- Payment -->
        <section aria-labelledby="pf-pay" class="rounded-2xl bg-white border border-slate-200 p-5 sm:p-6 space-y-3">
          <h2 id="pf-pay" class="text-lg font-semibold">3. {{ $t('publicForm.payment') }}</h2>
          <label v-for="m in form.payment_methods" :key="m" class="flex items-start gap-3 rounded-xl border p-3 cursor-pointer"
            :class="form_.payment_method === m ? 'border-[var(--accent)] bg-slate-50' : 'border-slate-200'">
            <input v-model="form_.payment_method" type="radio" name="payment_method" :value="m" class="mt-0.5 accent-[var(--accent)]" />
            <span>
              <span class="block text-sm font-medium">{{ $t(`publicForm.pay_${m}`) }}</span>
              <span class="block text-xs text-slate-500">{{ $t(`publicForm.pay_${m}_help`) }}</span>
            </span>
          </label>
          <p v-if="err('payment_method')" class="text-xs text-red-600">{{ err('payment_method') }}</p>
        </section>

        <!-- Summary -->
        <section aria-labelledby="pf-summary" class="rounded-2xl bg-white border border-slate-200 p-5 sm:p-6">
          <h2 id="pf-summary" class="text-lg font-semibold mb-3">{{ $t('publicForm.summary') }}</h2>
          <p v-if="!lines.length" class="text-sm text-slate-500">{{ $t('publicForm.nothingChosen') }}</p>
          <ul v-else class="divide-y divide-slate-100 text-sm">
            <li v-for="l in lines" :key="l.key" class="py-2 flex justify-between gap-3">
              <span>{{ l.qty }} × {{ l.label }}</span>
              <span class="tabular-nums">{{ money(l.qty * l.price) }}</span>
            </li>
          </ul>
          <dl class="mt-3 pt-3 border-t border-slate-200 space-y-1.5 text-sm">
            <div class="flex justify-between"><dt class="text-slate-500">{{ $t('publicForm.subtotal') }}</dt><dd class="tabular-nums">{{ money(subtotal) }}</dd></div>
            <div class="flex justify-between">
              <dt class="text-slate-500">{{ $t('publicForm.delivery') }}</dt>
              <dd class="tabular-nums">{{ shipping === 0 && lines.length ? $t('publicForm.free') : money(shipping) }}</dd>
            </div>
            <div v-if="merchant.tax_note" class="flex justify-between"><dt class="text-slate-500">{{ $t('publicForm.tax', { rate: merchant.tax_note }) }}</dt><dd class="tabular-nums">{{ money(tax) }}</dd></div>
            <div class="flex justify-between text-base font-semibold pt-1"><dt>{{ $t('publicForm.total') }}</dt><dd class="tabular-nums">{{ money(total) }}</dd></div>
          </dl>
          <p v-if="form.free_shipping_over && subtotal > 0 && subtotal < form.free_shipping_over" class="mt-2 text-xs text-slate-500">
            {{ $t('publicForm.freeOver', { amount: money(form.free_shipping_over - subtotal) }) }}
          </p>

          <div v-if="itemErrors.length" class="mt-4 rounded-xl bg-red-50 border border-red-200 p-3 text-sm text-red-700" role="alert">
            <p v-for="(e, i) in itemErrors" :key="i">{{ e }}</p>
          </div>

          <button type="submit" :disabled="form_.processing" class="mt-5 w-full rounded-xl py-3.5 text-white font-semibold bg-[var(--accent)] hover:opacity-90 disabled:opacity-60 transition-opacity">
            {{ form_.processing ? $t('publicForm.sending') : $t('publicForm.placeOrder', { total: money(total) }) }}
          </button>
          <p class="mt-3 text-xs text-slate-500 text-center">{{ $t('publicForm.confirmNote', { shop: merchant.name }) }}</p>
        </section>
      </form>
    </main>

    <footer class="py-8 text-center text-xs text-slate-400">{{ $t('publicForm.poweredBy') }}</footer>
  </div>
</template>

<script setup>
import { computed, defineComponent, h, nextTick, onMounted, reactive } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import { useI18n } from '@/i18n/index.js';
import { formatMoney } from '@/lib/money.js';

const props = defineProps({
  form: { type: Object, required: true },
  merchant: { type: Object, required: true },
  products: { type: Array, default: () => [] },
});

const { t, locale, setLocale } = useI18n();

onMounted(() => {
  // Customers have no account: follow their browser unless they picked a language here before.
  if (!localStorage.getItem('nexus_locale') && navigator.language?.toLowerCase().startsWith('sq')) setLocale('sq');
});

const accent = /^#[0-9a-f]{6}$/i.test(props.form.accent_color || '') ? props.form.accent_color : '#4f46e5';
const input = 'w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 outline-none focus:border-[var(--accent)] focus:ring-2 focus:ring-[var(--accent)]/20';
const money = (v) => formatMoney(v, props.merchant.currency || 'EUR');

const Field = defineComponent({
  props: { id: String, label: String, required: Boolean, error: String },
  setup(p, { slots, attrs }) {
    return () => h('div', { class: attrs.class }, [
      h('label', { for: p.id, class: 'block text-sm font-medium text-slate-700 mb-1' }, [p.label, p.required ? h('span', { class: 'text-red-600', 'aria-hidden': 'true' }, ' *') : null]),
      slots.default?.(),
      p.error ? h('p', { class: 'text-xs text-red-600 mt-1', id: `${p.id}-error` }, p.error) : null,
    ]);
  },
});

// ─── Cart ──────────────────────────────────────────
const qty = reactive({}); // "productId:variantId" -> quantity
const chosenVariant = reactive(Object.fromEntries(props.products.filter((p) => p.has_variants).map((p) => [p.id, p.variants[0]?.id])));

const keyOf = (p) => `${p.id}:${p.has_variants ? chosenVariant[p.id] : 0}`;
const variantOf = (p) => (p.has_variants ? p.variants.find((v) => v.id === chosenVariant[p.id]) : null);
const priceOf = (p) => variantOf(p)?.price ?? p.price;
const maxOf = (p) => (p.has_variants ? variantOf(p)?.max ?? 0 : p.max);
const qtyOf = (p) => qty[keyOf(p)] || 0;
const productQty = (p) => Object.entries(qty).filter(([k, n]) => k.startsWith(`${p.id}:`) && n > 0).reduce((s, [, n]) => s + n, 0);

function step(p, delta) {
  const k = keyOf(p);
  qty[k] = Math.min(maxOf(p), Math.max(0, (qty[k] || 0) + delta));
}

const lines = computed(() => Object.entries(qty).filter(([, n]) => n > 0).map(([key, n]) => {
  const [pid, vid] = key.split(':').map(Number);
  const p = props.products.find((x) => x.id === pid);
  const v = vid ? p?.variants.find((x) => x.id === vid) : null;
  if (!p || (vid && !v)) return null;
  return { key, product_id: pid, variant_id: vid || null, qty: n, price: v ? v.price : p.price, label: v ? `${p.name} (${v.name})` : p.name };
}).filter(Boolean));

const subtotal = computed(() => lines.value.reduce((s, l) => s + l.qty * l.price, 0));
const shipping = computed(() => {
  if (!lines.value.length) return 0;
  if (props.form.free_shipping_over !== null && subtotal.value >= props.form.free_shipping_over) return 0;
  return props.form.shipping_cost;
});
const tax = computed(() => (props.merchant.tax_note ? Math.round(subtotal.value * props.merchant.tax_note) / 100 : 0));
const total = computed(() => subtotal.value + shipping.value + tax.value);

// ─── Submit ────────────────────────────────────────
function uuid() {
  if (crypto.randomUUID) return crypto.randomUUID();
  const b = crypto.getRandomValues(new Uint8Array(16));
  b[6] = (b[6] & 0x0f) | 0x40;
  b[8] = (b[8] & 0x3f) | 0x80;
  const hex = [...b].map((x) => x.toString(16).padStart(2, '0')).join('');
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

const form_ = useForm({
  token: uuid(), // one per page view, so a double submit makes one order
  website: '',
  customer_name: '',
  customer_phone: '',
  email: '',
  shipping_city: '',
  shipping_neighborhood: '',
  shipping_street: '',
  shipping_notes: '',
  payment_method: props.form.payment_methods[0],
});

const clientErrors = reactive({});
const err = (field) => clientErrors[field] || form_.errors[field];
const itemErrors = computed(() => [
  ...(clientErrors.items ? [clientErrors.items] : []),
  ...Object.entries(form_.errors).filter(([k]) => k === 'items' || k.startsWith('items.') || k === 'limit').map(([, v]) => v),
]);

function validate() {
  Object.keys(clientErrors).forEach((k) => delete clientErrors[k]);
  if (!lines.value.length) clientErrors.items = t('publicForm.errNoItems');
  for (const f of ['customer_name', 'customer_phone', 'shipping_city', 'shipping_street']) {
    if (!String(form_[f]).trim()) clientErrors[f] = t('publicForm.errRequired');
  }
  if (form_.customer_phone.trim() && !/^\+?[\d\s\-()]{6,}$/.test(form_.customer_phone.trim())) clientErrors.customer_phone = t('publicForm.errPhone');
  return Object.keys(clientErrors).length === 0;
}

async function focusFirstError() {
  await nextTick();
  document.querySelector('[aria-invalid="true"], [role="alert"]')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
}

function submit() {
  if (!validate()) return focusFirstError();
  form_
    .transform((d) => ({
      ...d,
      email: props.form.ask_email && d.email ? d.email : undefined,
      items: lines.value.map((l) => ({ product_id: l.product_id, variant_id: l.variant_id, qty: l.qty })),
    }))
    .post(`/f/${props.form.slug}`, { preserveScroll: true, onError: focusFirstError });
}
</script>
