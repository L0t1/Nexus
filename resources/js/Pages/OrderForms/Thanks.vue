<template>
  <Head :title="`${$t('publicForm.thanksTitle')} · ${merchant.name}`" />
  <div class="min-h-screen bg-slate-50 text-slate-900 py-10 px-4" :style="{ '--accent': accent }">
    <main class="max-w-lg mx-auto rounded-2xl bg-white border border-slate-200 p-6 sm:p-8">
      <div class="w-14 h-14 rounded-full mx-auto flex items-center justify-center bg-[var(--accent)] text-white" aria-hidden="true">
        <svg class="w-7 h-7" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" /></svg>
      </div>
      <h1 class="mt-4 text-2xl font-bold text-center">{{ $t('publicForm.thanksTitle') }}</h1>
      <p class="mt-2 text-center text-slate-600">
        {{ order.status === 'draft' ? $t('publicForm.thanksPending', { shop: merchant.name }) : $t('publicForm.thanksConfirmed', { shop: merchant.name }) }}
      </p>
      <p v-if="form.success_message" class="mt-4 rounded-xl bg-slate-50 p-4 text-sm text-slate-700 whitespace-pre-line">{{ form.success_message }}</p>

      <dl class="mt-6 text-sm">
        <div class="flex justify-between py-2 border-b border-slate-100">
          <dt class="text-slate-500">{{ $t('publicForm.orderNumber') }}</dt>
          <dd class="font-mono font-semibold">{{ order.number }}</dd>
        </div>
        <div class="flex justify-between py-2 border-b border-slate-100">
          <dt class="text-slate-500">{{ $t('publicForm.payment') }}</dt>
          <dd>{{ $t(`publicForm.pay_${order.payment_method}`) }}</dd>
        </div>
      </dl>

      <ul class="mt-4 divide-y divide-slate-100 text-sm">
        <li v-for="(l, i) in order.items" :key="i" class="py-2 flex justify-between gap-3">
          <span>{{ l.qty }} × {{ l.name }}</span>
          <span class="tabular-nums">{{ money(l.total) }}</span>
        </li>
      </ul>
      <dl class="mt-3 pt-3 border-t border-slate-200 space-y-1.5 text-sm">
        <div class="flex justify-between"><dt class="text-slate-500">{{ $t('publicForm.subtotal') }}</dt><dd class="tabular-nums">{{ money(order.subtotal) }}</dd></div>
        <div v-if="order.discount > 0" class="flex justify-between"><dt class="text-slate-500">{{ $t('publicForm.discount') }}</dt><dd class="tabular-nums">−{{ money(order.discount) }}</dd></div>
        <div class="flex justify-between"><dt class="text-slate-500">{{ $t('publicForm.delivery') }}</dt><dd class="tabular-nums">{{ order.shipping > 0 ? money(order.shipping) : $t('publicForm.free') }}</dd></div>
        <div v-if="order.tax > 0" class="flex justify-between"><dt class="text-slate-500">{{ $t('publicForm.taxLine') }}</dt><dd class="tabular-nums">{{ money(order.tax) }}</dd></div>
        <div class="flex justify-between text-base font-semibold pt-1"><dt>{{ $t('publicForm.total') }}</dt><dd class="tabular-nums">{{ money(order.total) }}</dd></div>
      </dl>

      <p v-if="order.payment_method === 'bank_transfer'" class="mt-5 text-xs text-slate-500">{{ $t('publicForm.bankNote', { shop: merchant.name }) }}</p>
      <p class="mt-5 text-xs text-slate-500">{{ $t('publicForm.keepNumber') }}</p>

      <Link :href="`/f/${form.slug}`" class="mt-6 block text-center text-sm font-medium text-[var(--accent)] hover:underline">{{ $t('publicForm.orderAgain') }}</Link>
    </main>
    <footer class="py-8 text-center text-xs text-slate-400">{{ $t('publicForm.poweredBy') }}</footer>
  </div>
</template>

<script setup>
import { onMounted } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import { useI18n } from '@/i18n/index.js';
import { formatMoney } from '@/lib/money.js';

const props = defineProps({
  form: { type: Object, required: true },
  merchant: { type: Object, required: true },
  order: { type: Object, required: true },
});

const { setLocale } = useI18n();
onMounted(() => {
  if (!localStorage.getItem('nexus_locale') && navigator.language?.toLowerCase().startsWith('sq')) setLocale('sq');
});

const accent = /^#[0-9a-f]{6}$/i.test(props.form.accent_color || '') ? props.form.accent_color : '#4f46e5';
const money = (v) => formatMoney(v, props.merchant.currency || 'EUR');
</script>
