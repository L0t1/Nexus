<template>
  <AuthenticatedLayout :title="$t('orderForms.title')">
    <div class="space-y-6 animate-fade-in">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 class="text-2xl font-bold text-nexus-100">{{ $t('orderForms.title') }}</h2>
          <p class="text-nexus-500 text-sm mt-1">{{ $t('orderForms.subtitle') }}</p>
        </div>
        <button v-if="isAdmin" @click="openEditor()" class="btn-primary text-sm">+ {{ $t('orderForms.new') }}</button>
      </div>

      <div v-if="!forms.length" class="glass rounded-2xl p-10 text-center">
        <p class="text-nexus-200 font-medium">{{ $t('orderForms.emptyTitle') }}</p>
        <p class="text-sm text-nexus-500 mt-1 max-w-md mx-auto">{{ $t('orderForms.emptyBody') }}</p>
        <button v-if="isAdmin" @click="openEditor()" class="btn-primary text-sm mt-5">{{ $t('orderForms.createFirst') }}</button>
      </div>

      <div v-else class="grid grid-cols-1 lg:grid-cols-2 gap-4">
        <article v-for="f in forms" :key="f.id" class="glass rounded-2xl p-5 flex flex-col gap-4" :class="!f.is_active && 'opacity-70'">
          <div class="flex items-start gap-3">
            <span class="w-3 h-3 rounded-full mt-1.5 shrink-0" :style="{ background: f.accent_color || '#4f46e5' }" aria-hidden="true"></span>
            <div class="min-w-0 flex-1">
              <h3 class="text-base font-semibold text-nexus-100 truncate">{{ f.title }}</h3>
              <p class="text-xs text-nexus-500">
                {{ f.product_ids ? $t('orderForms.someProducts', { n: f.product_ids.length }) : $t('orderForms.allProducts') }}
                · {{ f.payment_methods.map((m) => $t(`publicForm.pay_${m}`)).join(', ') }}
                · {{ f.auto_confirm ? $t('orderForms.autoConfirmOn') : $t('orderForms.autoConfirmOff') }}
              </p>
            </div>
            <span class="text-[10px] uppercase font-bold px-2 py-0.5 rounded-full" :class="f.is_active ? 'bg-accent-emerald/15 text-accent-emerald' : 'bg-white/5 text-nexus-500'">
              {{ f.is_active ? $t('orderForms.live') : $t('orderForms.paused') }}
            </span>
          </div>

          <div class="flex items-center gap-2 rounded-xl bg-white/[0.03] border border-white/[0.06] p-2">
            <input :value="f.url" readonly class="flex-1 min-w-0 bg-transparent text-xs text-nexus-300 font-mono outline-none px-1" :aria-label="$t('orderForms.link')" @focus="$event.target.select()" />
            <button @click="copy(f)" class="btn-secondary text-xs py-1 px-2.5">{{ copied === f.id ? $t('orderForms.copied') : $t('orderForms.copy') }}</button>
            <a :href="f.url" target="_blank" rel="noopener" class="btn-secondary text-xs py-1 px-2.5">{{ $t('orderForms.open') }}</a>
          </div>

          <dl class="grid grid-cols-3 gap-3">
            <div class="rounded-xl bg-white/[0.03] p-3">
              <dt class="text-[11px] text-nexus-500">{{ $t('orderForms.submissions') }}</dt>
              <dd class="text-lg font-bold text-nexus-100">{{ f.submissions_count }}</dd>
            </div>
            <div class="rounded-xl bg-white/[0.03] p-3">
              <dt class="text-[11px] text-nexus-500">{{ $t('orderForms.orders') }}</dt>
              <dd class="text-lg font-bold text-nexus-100">{{ f.orders_count }}</dd>
            </div>
            <div class="rounded-xl bg-white/[0.03] p-3">
              <dt class="text-[11px] text-nexus-500">{{ $t('orderForms.confirmed') }}</dt>
              <dd class="text-lg font-bold text-nexus-100">{{ f.confirmed_count }}</dd>
            </div>
          </dl>

          <div class="flex flex-wrap gap-2 mt-auto [&_a]:whitespace-nowrap [&_button]:whitespace-nowrap">
            <Link :href="`/orders?source=form`" class="btn-secondary text-xs py-1.5 px-3">{{ $t('orderForms.viewOrders') }}</Link>
            <template v-if="isAdmin">
              <button @click="openEditor(f)" class="btn-secondary text-xs py-1.5 px-3">{{ $t('common.edit') }}</button>
              <button @click="toggleActive(f)" class="btn-secondary text-xs py-1.5 px-3">{{ f.is_active ? $t('orderForms.pause') : $t('orderForms.resume') }}</button>
              <button @click="formToDelete = f" class="ml-auto text-xs text-nexus-500 hover:text-accent-rose">{{ $t('common.delete') }}</button>
            </template>
          </div>
        </article>
      </div>
    </div>

    <!-- Editor -->
    <div v-if="editor" class="fixed inset-0 z-[100] flex justify-end" role="dialog" aria-modal="true" aria-labelledby="of-title" @keydown.esc="editor = false">
      <div class="absolute inset-0 bg-black/60" @click="editor = false" aria-hidden="true"></div>
      <form @submit.prevent="save" novalidate class="relative w-full max-w-xl h-full overflow-y-auto glass-strong border-l border-white/10 p-6 space-y-5">
        <div class="flex items-center justify-between">
          <h3 id="of-title" class="text-lg font-bold text-nexus-100">{{ data.id ? $t('orderForms.edit') : $t('orderForms.new') }}</h3>
          <button type="button" @click="editor = false" class="text-nexus-500 hover:text-nexus-200 text-xl leading-none" :aria-label="$t('common.close')">×</button>
        </div>

        <div>
          <label for="of-name" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('orderForms.formTitle') }} *</label>
          <input id="of-name" v-model="data.title" type="text" maxlength="120" class="input-premium" :placeholder="$t('orderForms.formTitlePlaceholder')" />
          <p v-if="data.errors.title" class="text-[11px] text-accent-rose mt-1">{{ data.errors.title }}</p>
        </div>

        <div v-if="!data.id">
          <label for="of-slug" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('orderForms.slug') }}</label>
          <div class="flex items-center gap-1 text-sm">
            <span class="text-nexus-500 font-mono text-xs">{{ origin }}/f/</span>
            <input id="of-slug" v-model="data.slug" type="text" maxlength="60" class="input-premium font-mono text-sm" :placeholder="$t('orderForms.slugPlaceholder')" />
          </div>
          <p class="text-[11px] mt-1" :class="data.errors.slug ? 'text-accent-rose' : 'text-nexus-600'">{{ data.errors.slug || $t('orderForms.slugHelp') }}</p>
        </div>

        <div>
          <label for="of-desc" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('orderForms.description') }}</label>
          <textarea id="of-desc" v-model="data.description" rows="3" maxlength="2000" class="input-premium resize-none" :placeholder="$t('orderForms.descriptionPlaceholder')"></textarea>
        </div>

        <fieldset class="space-y-2">
          <legend class="text-xs font-medium text-nexus-400 mb-1">{{ $t('orderForms.products') }}</legend>
          <label class="flex items-center gap-2 text-sm text-nexus-300"><input v-model="data.all_products" type="radio" :value="true" /> {{ $t('orderForms.allProductsOption') }}</label>
          <label class="flex items-center gap-2 text-sm text-nexus-300"><input v-model="data.all_products" type="radio" :value="false" /> {{ $t('orderForms.chooseProducts') }}</label>
          <div v-if="!data.all_products" class="max-h-56 overflow-y-auto rounded-xl border border-white/[0.06] divide-y divide-white/[0.04]">
            <p v-if="!products.length" class="p-3 text-xs text-nexus-500">{{ $t('orderForms.noProducts') }}</p>
            <label v-for="p in products" :key="p.id" class="flex items-center gap-2 px-3 py-2 text-sm text-nexus-300 hover:bg-white/[0.02]">
              <input v-model="data.product_ids" type="checkbox" :value="p.id" class="rounded" />
              <span class="flex-1 truncate">{{ p.name }}</span>
              <span class="text-xs text-nexus-500">{{ money(p.price) }}</span>
            </label>
          </div>
          <p v-if="data.errors.product_ids" class="text-[11px] text-accent-rose">{{ data.errors.product_ids }}</p>
        </fieldset>

        <fieldset>
          <legend class="text-xs font-medium text-nexus-400 mb-1">{{ $t('orderForms.paymentMethods') }} *</legend>
          <div class="flex flex-wrap gap-4">
            <label v-for="m in ['cod', 'bank_transfer']" :key="m" class="flex items-center gap-2 text-sm text-nexus-300">
              <input v-model="data.payment_methods" type="checkbox" :value="m" class="rounded" /> {{ $t(`publicForm.pay_${m}`) }}
            </label>
          </div>
          <p class="text-[11px] mt-1" :class="data.errors.payment_methods ? 'text-accent-rose' : 'text-nexus-600'">{{ data.errors.payment_methods || $t('orderForms.paymentHelp') }}</p>
        </fieldset>

        <div class="grid grid-cols-2 gap-3">
          <div>
            <label for="of-ship" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('orderForms.shippingCost') }} *</label>
            <input id="of-ship" v-model="data.shipping_cost" type="number" min="0" step="0.01" class="input-premium" />
            <p v-if="data.errors.shipping_cost" class="text-[11px] text-accent-rose mt-1">{{ data.errors.shipping_cost }}</p>
          </div>
          <div>
            <label for="of-free" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('orderForms.freeOver') }}</label>
            <input id="of-free" v-model="data.free_shipping_over" type="number" min="0" step="0.01" class="input-premium" :placeholder="$t('orderForms.freeOverPlaceholder')" />
          </div>
        </div>

        <div class="space-y-3">
          <label class="flex items-start gap-3 text-sm text-nexus-300">
            <input v-model="data.auto_confirm" type="checkbox" class="rounded mt-0.5" />
            <span><span class="block">{{ $t('orderForms.autoConfirm') }}</span><span class="block text-[11px] text-nexus-500">{{ $t('orderForms.autoConfirmHelp') }}</span></span>
          </label>
          <label class="flex items-start gap-3 text-sm text-nexus-300">
            <input v-model="data.ask_email" type="checkbox" class="rounded mt-0.5" />
            <span>{{ $t('orderForms.askEmail') }}</span>
          </label>
          <label class="flex items-start gap-3 text-sm text-nexus-300">
            <input v-model="data.is_active" type="checkbox" class="rounded mt-0.5" />
            <span>{{ $t('orderForms.active') }}</span>
          </label>
        </div>

        <div>
          <label for="of-success" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('orderForms.successMessage') }}</label>
          <textarea id="of-success" v-model="data.success_message" rows="2" maxlength="1000" class="input-premium resize-none" :placeholder="$t('orderForms.successPlaceholder')"></textarea>
        </div>

        <div class="flex items-center gap-3">
          <label for="of-color" class="text-xs font-medium text-nexus-400">{{ $t('orderForms.color') }}</label>
          <input id="of-color" v-model="data.accent_color" type="color" class="w-10 h-8 rounded bg-transparent border border-white/10 cursor-pointer" />
          <span class="text-xs font-mono text-nexus-500">{{ data.accent_color }}</span>
        </div>

        <div class="flex justify-end gap-2 pt-2">
          <button type="button" class="btn-secondary text-sm" @click="editor = false">{{ $t('common.cancel') }}</button>
          <button type="submit" class="btn-primary text-sm" :disabled="data.processing">{{ data.id ? $t('common.save') : $t('orderForms.create') }}</button>
        </div>
      </form>
    </div>

    <ConfirmModal
      :show="!!formToDelete"
      :title="$t('orderForms.deleteTitle')"
      :message="$t('orderForms.deleteBody', { name: formToDelete?.title || '' })"
      @close="formToDelete = null"
      @confirm="destroy"
    />
  </AuthenticatedLayout>
</template>

<script setup>
import { computed, ref } from 'vue';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import { formatMoney } from '@/lib/money.js';

defineProps({
  forms: { type: Array, default: () => [] },
  products: { type: Array, default: () => [] },
});

const page = usePage();
const isAdmin = computed(() => page.props.auth?.user?.roles?.includes('admin'));
const money = (v) => formatMoney(v, page.props.auth?.merchant?.currency || 'EUR');
const origin = typeof window !== 'undefined' ? window.location.host : '';

const editor = ref(false);
const formToDelete = ref(null);
const copied = ref(null);

const blank = () => ({
  id: null, title: '', slug: '', description: '', all_products: true, product_ids: [],
  payment_methods: ['cod'], shipping_cost: '0', free_shipping_over: '', auto_confirm: false,
  ask_email: false, success_message: '', accent_color: '#4f46e5', is_active: true,
});
const data = useForm(blank());

function openEditor(f = null) {
  data.defaults(blank());
  data.reset();
  data.clearErrors();
  if (f) {
    Object.assign(data, {
      id: f.id, title: f.title, slug: f.slug, description: f.description || '',
      all_products: f.product_ids === null, product_ids: f.product_ids || [],
      payment_methods: [...f.payment_methods], shipping_cost: String(f.shipping_cost ?? 0),
      free_shipping_over: f.free_shipping_over ?? '', auto_confirm: f.auto_confirm, ask_email: f.ask_email,
      success_message: f.success_message || '', accent_color: f.accent_color || '#4f46e5', is_active: f.is_active,
    });
  }
  editor.value = true;
}

function payload(d) {
  const { id, ...rest } = d;
  return {
    ...rest,
    slug: rest.slug?.trim() || null,
    product_ids: rest.all_products ? [] : rest.product_ids,
    free_shipping_over: rest.free_shipping_over === '' || rest.free_shipping_over === null ? null : rest.free_shipping_over,
  };
}

function save() {
  const options = { preserveScroll: true, onSuccess: () => { editor.value = false; } };
  const tx = data.transform(payload);
  data.id ? tx.put(`/order-forms/${data.id}`, options) : tx.post('/order-forms', options);
}

function toggleActive(f) {
  router.put(`/order-forms/${f.id}`, payload({
    ...f, all_products: f.product_ids === null, product_ids: f.product_ids || [], is_active: !f.is_active,
  }), { preserveScroll: true });
}

function destroy() {
  router.delete(`/order-forms/${formToDelete.value.id}`, { preserveScroll: true, onFinish: () => { formToDelete.value = null; } });
}

async function copy(f) {
  try {
    await navigator.clipboard.writeText(f.url);
    copied.value = f.id;
    setTimeout(() => { if (copied.value === f.id) copied.value = null; }, 2000);
  } catch {
    // Clipboard blocked (http or permissions): the field is selectable instead.
  }
}
</script>
