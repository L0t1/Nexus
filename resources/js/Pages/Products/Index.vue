<template>
  <AuthenticatedLayout :title="$t('products.title')">
    <div class="space-y-6 animate-fade-in">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 class="text-2xl font-bold text-nexus-100">{{ $t('products.title') }}</h2>
          <p class="text-nexus-500 text-sm mt-1">{{ $t('products.subtitle') }}</p>
        </div>
        <div class="flex items-center gap-2">
          <a v-if="$page.props.auth?.user?.roles?.includes('admin')" href="/export/products" class="btn-secondary text-sm">{{ $t('common.export') }}</a>
          <button @click="openCreateModal" class="btn-primary text-sm flex items-center gap-2">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" /></svg>
            {{ $t('products.addProduct') }}
          </button>
        </div>
      </div>

      <div class="flex flex-wrap items-center gap-3">
        <form @submit.prevent="applyFilters" role="search" class="w-full sm:w-72">
          <label for="product-search" class="sr-only">{{ $t('common.search') }}</label>
          <input id="product-search" v-model="search" type="search" :placeholder="$t('inventory.searchProducts')" class="input-premium text-sm" />
        </form>
        <div v-if="categories.length">
          <label for="product-category-filter" class="sr-only">{{ $t('products.category') }}</label>
          <select id="product-category-filter" v-model="category" class="input-premium text-sm" @change="applyFilters">
            <option value="">{{ $t('products.allCategories') }}</option>
            <option v-for="c in categories" :key="c" :value="c">{{ c }}</option>
          </select>
        </div>
        <label class="flex items-center gap-2 text-sm text-nexus-400">
          <input v-model="lowOnly" type="checkbox" class="rounded" @change="applyFilters" /> {{ $t('inventory.lowStockOnly') }}
        </label>
      </div>

      <div class="glass rounded-2xl overflow-hidden">
        <div class="overflow-x-auto">
          <table class="w-full text-left border-collapse min-w-[760px]">
            <thead>
              <tr class="border-b border-white/[0.04] text-xs uppercase tracking-wider text-nexus-600 bg-white/[0.01]">
                <th scope="col" class="px-6 py-4 font-medium">{{ $t('products.product') }}</th>
                <th scope="col" class="px-6 py-4 font-medium">{{ $t('products.price') }}</th>
                <th scope="col" class="px-6 py-4 font-medium">{{ $t('inventory.onHand') }}</th>
                <th scope="col" class="px-6 py-4 font-medium">{{ $t('inventory.reserved') }}</th>
                <th scope="col" class="px-6 py-4 font-medium">{{ $t('inventory.available') }}</th>
                <th scope="col" class="px-6 py-4 font-medium">{{ $t('products.status') }}</th>
                <th scope="col" class="px-6 py-4 font-medium text-right">{{ $t('common.actions') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-white/[0.04]">
              <template v-for="product in products.data" :key="product.id">
                <tr class="hover:bg-white/[0.01] transition-colors">
                  <td class="px-6 py-4">
                    <div class="flex items-center gap-3">
                      <div class="w-10 h-10 rounded-lg overflow-hidden bg-white/[0.03] border border-white/[0.06] shrink-0 flex items-center justify-center">
                        <img v-if="product.image_url" :src="product.image_url" alt="" class="w-full h-full object-cover" />
                      </div>
                      <div class="min-w-0">
                        <div class="text-sm font-medium text-nexus-200">{{ product.name }}</div>
                        <div class="text-xs text-nexus-600">{{ product.sku || '—' }}<span v-if="product.category"> · {{ product.category }}</span><span v-if="product.variants.length"> · {{ $t('inventory.optionCount', { n: product.variants.length }) }}</span></div>
                      </div>
                    </div>
                  </td>
                  <td class="px-6 py-4 text-sm font-medium text-nexus-200">{{ money(product.price) }}</td>
                  <template v-if="product.track_stock">
                    <td class="px-6 py-4 text-sm" :class="product.stock < 0 ? 'text-accent-rose font-bold' : 'text-nexus-300'">{{ product.stock }}</td>
                    <td class="px-6 py-4 text-sm text-nexus-400">{{ product.reserved }}</td>
                    <td class="px-6 py-4 text-sm font-semibold" :class="stockClass(product.available)">{{ product.available }}</td>
                  </template>
                  <td v-else colspan="3" class="px-6 py-4 text-xs text-nexus-500">{{ $t('inventory.notTracked') }}</td>
                  <td class="px-6 py-4">
                    <span class="px-2 py-1 rounded-md text-[10px] font-bold uppercase tracking-wider" :class="product.is_active ? 'bg-accent-emerald/10 text-accent-emerald' : 'bg-nexus-600/20 text-nexus-500'">
                      {{ product.is_active ? $t('products.active') : $t('inventory.hidden') }}
                    </span>
                  </td>
                  <td class="px-6 py-4 text-right">
                    <div class="flex items-center justify-end gap-1">
                      <button v-if="product.track_stock" @click="openStock(product)" class="px-2 py-1 text-xs text-nexus-400 hover:text-nexus-200 rounded-lg hover:bg-white/5">{{ $t('inventory.adjust') }}</button>
                      <button @click="openHistory(product)" class="px-2 py-1 text-xs text-nexus-400 hover:text-nexus-200 rounded-lg hover:bg-white/5">{{ $t('inventory.history') }}</button>
                      <button @click="openEditModal(product)" class="p-1.5 text-nexus-500 hover:text-nexus-300 rounded-lg hover:bg-white/5" :aria-label="$t('products.editProduct') + ': ' + product.name">
                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" /></svg>
                      </button>
                      <button v-if="isAdmin" @click="productToDelete = product" class="p-1.5 text-nexus-500 hover:text-accent-rose rounded-lg hover:bg-accent-rose/10" :aria-label="$t('products.deleteTitle') + ': ' + product.name">
                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" /></svg>
                      </button>
                    </div>
                  </td>
                </tr>
                <tr v-for="v in product.variants" :key="'v' + v.id" class="bg-white/[0.01]">
                  <td class="pl-20 pr-6 py-2 text-xs text-nexus-400">{{ v.name }}<span v-if="v.sku" class="text-nexus-600"> · {{ v.sku }}</span><span v-if="!v.is_active" class="text-nexus-600"> · {{ $t('inventory.hidden') }}</span></td>
                  <td class="px-6 py-2 text-xs text-nexus-400">{{ money(v.price ?? product.price) }}</td>
                  <template v-if="product.track_stock">
                    <td class="px-6 py-2 text-xs" :class="v.stock < 0 ? 'text-accent-rose' : 'text-nexus-400'">{{ v.stock }}</td>
                    <td class="px-6 py-2 text-xs text-nexus-500">{{ v.reserved }}</td>
                    <td class="px-6 py-2 text-xs font-semibold" :class="stockClass(v.available)">{{ v.available }}</td>
                  </template>
                  <td v-else colspan="3"></td>
                  <td colspan="2"></td>
                </tr>
              </template>
              <tr v-if="products.data.length === 0">
                <td colspan="7" class="px-6 py-12 text-center text-sm text-nexus-500">{{ $t('products.noProducts') }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <nav v-if="products.links && products.links.length > 3" class="px-6 py-4 border-t border-white/[0.04] flex flex-wrap items-center justify-center gap-1" :aria-label="$t('common.pagination')">
          <Link v-for="(link, i) in products.links" :key="i" :href="link.url || '#'" preserve-scroll class="px-3 py-1.5 rounded-lg text-sm font-medium transition-colors" :class="[link.active ? 'bg-nexus-500/20 text-nexus-200' : 'text-nexus-500 hover:text-nexus-300', !link.url && 'pointer-events-none opacity-40']" v-html="link.label" />
        </nav>
      </div>
    </div>

    <!-- Product modal -->
    <div v-if="isModalOpen" class="fixed inset-0 z-[100] flex items-center justify-center p-4" role="dialog" aria-modal="true" aria-labelledby="product-modal-title" @keydown.esc="closeModal">
      <div class="absolute inset-0 bg-black/60 backdrop-blur-sm" @click="closeModal" aria-hidden="true"></div>
      <div class="relative w-full max-w-2xl glass-strong border border-white/10 rounded-2xl shadow-2xl overflow-hidden flex flex-col max-h-[90vh]">
        <div class="px-6 py-4 border-b border-white/[0.06] flex items-center justify-between shrink-0">
          <h3 id="product-modal-title" class="text-lg font-bold text-nexus-100">{{ editingId ? $t('products.editProduct') : $t('products.addProduct') }}</h3>
          <button @click="closeModal" class="p-1.5 text-nexus-500 hover:text-nexus-300 rounded-lg" :aria-label="$t('common.close')"><svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg></button>
        </div>
        <form @submit.prevent="submit" novalidate class="p-6 overflow-y-auto space-y-4">
          <div v-if="errors.variants || errors.product" role="alert" class="rounded-xl border border-accent-rose/30 bg-accent-rose/10 px-3 py-2 text-xs text-accent-rose">{{ errors.variants || errors.product }}</div>

          <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div class="sm:col-span-2">
              <label for="p-name" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('products.productName') }} *</label>
              <input id="p-name" v-model="form.name" type="text" class="input-premium" :placeholder="$t('products.namePlaceholder')" />
              <p v-if="errors.name" class="text-[11px] text-accent-rose mt-1">{{ errors.name }}</p>
            </div>
            <div>
              <label for="p-sku" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('products.sku') }}</label>
              <input id="p-sku" v-model="form.sku" type="text" class="input-premium" placeholder="PROD-001" />
              <p v-if="errors.sku" class="text-[11px] text-accent-rose mt-1">{{ errors.sku }}</p>
            </div>
            <div>
              <label for="p-price" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('products.price') }} ({{ currency }}) *</label>
              <input id="p-price" v-model="form.price" type="number" min="0" step="0.01" class="input-premium" />
              <p v-if="errors.price" class="text-[11px] text-accent-rose mt-1">{{ errors.price }}</p>
            </div>
            <div>
              <label for="p-category" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('products.category') }}</label>
              <input id="p-category" v-model="form.category" type="text" list="p-category-list" maxlength="100" class="input-premium" :placeholder="$t('products.categoryPlaceholder')" />
              <datalist id="p-category-list"><option v-for="c in categories" :key="c" :value="c" /></datalist>
              <p v-if="errors.category" class="text-[11px] text-accent-rose mt-1">{{ errors.category }}</p>
            </div>
            <div>
              <label for="p-cost" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('products.costPrice') }} ({{ currency }})</label>
              <input id="p-cost" v-model="form.cost_price" type="number" min="0" step="0.01" class="input-premium" />
              <p class="text-[11px] text-nexus-600 mt-1">{{ $t('products.costPriceHelp') }}</p>
              <p v-if="errors.cost_price" class="text-[11px] text-accent-rose mt-1">{{ errors.cost_price }}</p>
            </div>
            <label class="flex items-center gap-2 text-sm text-nexus-300">
              <input v-model="form.is_active" type="checkbox" class="rounded" /> {{ $t('inventory.visible') }}
            </label>
            <label class="flex items-center gap-2 text-sm text-nexus-300">
              <input v-model="form.track_stock" type="checkbox" class="rounded" /> {{ $t('inventory.trackStock') }}
            </label>
            <div v-if="form.track_stock && !form.variants.length">
              <label for="p-stock" class="block text-xs font-medium text-nexus-400 mb-1">{{ editingId ? $t('inventory.countedStock') : $t('inventory.openingStock') }}</label>
              <input id="p-stock" v-model="form.stock" type="number" min="0" class="input-premium" />
              <p class="text-[11px] text-nexus-600 mt-1">{{ editingId ? $t('inventory.countedStockHelp') : $t('inventory.openingStockHelp') }}</p>
              <p v-if="errors.stock" class="text-[11px] text-accent-rose mt-1">{{ errors.stock }}</p>
            </div>
          </div>

          <!-- Variants -->
          <fieldset class="pt-4 border-t border-white/[0.06] space-y-2">
            <legend class="text-sm font-semibold text-nexus-200">{{ $t('inventory.options') }}</legend>
            <p class="text-xs text-nexus-500">{{ $t('inventory.optionsHelp') }}</p>
            <div v-for="(v, i) in form.variants" :key="v.key" class="grid grid-cols-12 gap-2 items-start">
              <div class="col-span-4">
                <label :for="`v-name-${i}`" class="sr-only">{{ $t('inventory.optionName') }}</label>
                <input :id="`v-name-${i}`" v-model="v.name" type="text" :placeholder="$t('inventory.optionName')" class="input-premium text-sm" />
                <p v-if="errors[`variants.${i}.name`]" class="text-[11px] text-accent-rose mt-1">{{ errors[`variants.${i}.name`] }}</p>
              </div>
              <div class="col-span-3">
                <label :for="`v-sku-${i}`" class="sr-only">{{ $t('products.sku') }}</label>
                <input :id="`v-sku-${i}`" v-model="v.sku" type="text" :placeholder="$t('products.sku')" class="input-premium text-sm" />
              </div>
              <div class="col-span-2">
                <label :for="`v-price-${i}`" class="sr-only">{{ $t('products.price') }}</label>
                <input :id="`v-price-${i}`" v-model="v.price" type="number" min="0" step="0.01" :placeholder="$t('products.price')" class="input-premium text-sm" />
              </div>
              <div class="col-span-2">
                <label :for="`v-stock-${i}`" class="sr-only">{{ $t('inventory.onHand') }}</label>
                <input :id="`v-stock-${i}`" v-model="v.stock" type="number" min="0" :placeholder="$t('inventory.onHand')" :disabled="!form.track_stock" class="input-premium text-sm" />
              </div>
              <button type="button" @click="form.variants.splice(i, 1)" class="col-span-1 p-2 text-nexus-500 hover:text-accent-rose" :aria-label="$t('inventory.removeOption')">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
              </button>
            </div>
            <button type="button" @click="addVariant" class="text-xs font-medium text-nexus-300 hover:text-nexus-100">+ {{ $t('inventory.addOption') }}</button>
          </fieldset>

          <div class="pt-4 border-t border-white/[0.06]">
            <span class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('products.productImage') }}</span>
            <div class="flex items-center gap-4">
              <div class="w-16 h-16 rounded-xl overflow-hidden bg-white/[0.03] border border-white/[0.06] shrink-0">
                <img v-if="imagePreview" :src="imagePreview" alt="" class="w-full h-full object-cover" />
              </div>
              <label class="cursor-pointer">
                <span class="inline-flex items-center px-3 py-1.5 rounded-lg bg-white/[0.04] border border-white/[0.08] text-xs text-nexus-300 hover:bg-white/[0.08]">{{ $t('products.chooseImage') }}</span>
                <input type="file" accept="image/jpeg,image/png,image/webp" @change="onImageSelect" class="sr-only" />
              </label>
              <p class="text-[11px]" :class="errors.image ? 'text-accent-rose' : 'text-nexus-600'">{{ errors.image || 'JPG, PNG, WebP · 2 MB' }}</p>
            </div>
          </div>

          <div>
            <label for="p-desc" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('products.description') }}</label>
            <textarea id="p-desc" v-model="form.description" rows="3" class="input-premium resize-none" :placeholder="$t('products.detailsPlaceholder')"></textarea>
          </div>

          <div class="pt-4 flex items-center justify-end gap-3 border-t border-white/[0.06]">
            <button type="button" class="btn-secondary text-sm" @click="closeModal">{{ $t('common.cancel') }}</button>
            <button type="submit" class="btn-primary text-sm" :disabled="saving">{{ saving ? $t('common.processing') : $t('products.saveProduct') }}</button>
          </div>
        </form>
      </div>
    </div>

    <!-- Stock adjustment -->
    <div v-if="stockProduct" class="fixed inset-0 z-[100] flex items-center justify-center p-4" role="dialog" aria-modal="true" aria-labelledby="stock-title" @keydown.esc="stockProduct = null">
      <div class="absolute inset-0 bg-black/60" @click="stockProduct = null" aria-hidden="true"></div>
      <form @submit.prevent="submitStock" class="relative w-full max-w-sm glass-strong border border-white/10 rounded-2xl p-6 space-y-4">
        <h3 id="stock-title" class="text-base font-bold text-nexus-100">{{ $t('inventory.adjustTitle', { name: stockProduct.name }) }}</h3>
        <div v-if="stockProduct.variants.length">
          <label for="s-variant" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('inventory.option') }}</label>
          <select id="s-variant" v-model="stockForm.variant_id" class="input-premium">
            <option v-for="v in stockProduct.variants" :key="v.id" :value="v.id">{{ v.name }} ({{ v.stock }})</option>
          </select>
        </div>
        <div>
          <label for="s-type" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('inventory.reasonType') }}</label>
          <select id="s-type" v-model="stockForm.type" class="input-premium">
            <option value="restock">{{ $t('inventory.typeRestock') }}</option>
            <option value="adjustment">{{ $t('inventory.typeAdjustment') }}</option>
          </select>
        </div>
        <div>
          <label for="s-qty" class="block text-xs font-medium text-nexus-400 mb-1">{{ stockForm.type === 'restock' ? $t('inventory.unitsReceived') : $t('inventory.changeBy') }}</label>
          <input id="s-qty" v-model.number="stockForm.quantity" type="number" :min="stockForm.type === 'restock' ? 1 : undefined" class="input-premium" />
          <p v-if="stockForm.errors.quantity || stockForm.errors.variant_id" class="text-[11px] text-accent-rose mt-1">{{ stockForm.errors.quantity || stockForm.errors.variant_id }}</p>
        </div>
        <div>
          <label for="s-note" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('inventory.note') }}</label>
          <input id="s-note" v-model="stockForm.note" type="text" maxlength="255" class="input-premium" />
        </div>
        <div class="flex justify-end gap-2">
          <button type="button" class="btn-secondary text-sm" @click="stockProduct = null">{{ $t('common.cancel') }}</button>
          <button type="submit" class="btn-primary text-sm" :disabled="stockForm.processing">{{ $t('common.save') }}</button>
        </div>
      </form>
    </div>

    <!-- Stock history -->
    <div v-if="historyProduct" class="fixed inset-0 z-[100] flex justify-end" role="dialog" aria-modal="true" aria-labelledby="history-title" @keydown.esc="historyProduct = null">
      <div class="absolute inset-0 bg-black/60" @click="historyProduct = null" aria-hidden="true"></div>
      <div class="relative w-full sm:w-[30rem] h-full glass-strong border-l border-white/10 flex flex-col">
        <div class="px-5 py-4 border-b border-white/[0.06] flex items-center justify-between">
          <h3 id="history-title" class="text-sm font-semibold text-nexus-100">{{ $t('inventory.historyTitle', { name: historyProduct.name }) }}</h3>
          <button @click="historyProduct = null" class="text-nexus-500 hover:text-nexus-300" :aria-label="$t('common.close')"><svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg></button>
        </div>
        <div class="flex-1 overflow-y-auto p-5">
          <p v-if="historyLoading" class="text-sm text-nexus-500">{{ $t('common.loading') }}</p>
          <p v-else-if="historyError" class="text-sm text-accent-rose">{{ historyError }}</p>
          <p v-else-if="!history.length" class="text-sm text-nexus-500">{{ $t('inventory.noHistory') }}</p>
          <ul v-else class="space-y-3">
            <li v-for="m in history" :key="m.id" class="rounded-xl bg-white/[0.02] border border-white/[0.05] p-3">
              <div class="flex justify-between gap-3 text-sm">
                <span class="text-nexus-200">{{ $t('inventory.movement_' + m.type) }}<span v-if="m.variant" class="text-nexus-500"> · {{ m.variant }}</span></span>
                <span class="font-mono text-xs" :class="m.stock_change > 0 ? 'text-accent-emerald' : m.stock_change < 0 ? 'text-accent-rose' : 'text-nexus-400'">
                  {{ m.stock_change !== 0 ? signed(m.stock_change) + ' ' + $t('inventory.onHandShort') : signed(m.reserved_change) + ' ' + $t('inventory.reservedShort') }}
                </span>
              </div>
              <div class="text-[11px] text-nexus-500 mt-1">
                {{ formatDate(m.created_at) }}<span v-if="m.user"> · {{ m.user }}</span>
                <span v-if="m.order"> · <Link :href="`/orders/${m.order.id}`" class="underline">{{ m.order.number }}</Link></span>
                <span v-else-if="m.note"> · {{ m.note }}</span>
                · {{ $t('inventory.after', { stock: m.stock_after, reserved: m.reserved_after }) }}
              </div>
            </li>
          </ul>
        </div>
      </div>
    </div>

    <ConfirmModal
      :show="!!productToDelete"
      :title="$t('products.deleteTitle')"
      :message="$t('products.deleteConfirm').replace('{name}', productToDelete?.name || '')"
      @close="productToDelete = null"
      @confirm="executeDeleteProduct"
    />
  </AuthenticatedLayout>
</template>

<script setup>
import { computed, reactive, ref } from 'vue';
import { useForm, Link, router, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import { formatMoney } from '@/lib/money.js';
import { requestJson } from '@/lib/http.js';
import { useI18n } from '@/i18n/index.js';

const props = defineProps({
  products: { type: Object, required: true },
  filters: { type: Object, default: () => ({}) },
  categories: { type: Array, default: () => [] },
});

const { t } = useI18n();
const page = usePage();
const currency = computed(() => page.props.auth?.merchant?.currency || 'EUR');
const isAdmin = computed(() => page.props.auth?.user?.roles?.includes('admin'));
const money = (v) => formatMoney(v, currency.value);
const signed = (n) => (n > 0 ? `+${n}` : `${n}`);
const stockClass = (n) => (n > 10 ? 'text-accent-emerald' : n > 0 ? 'text-accent-amber' : 'text-accent-rose');
const formatDate = (d) => (d ? new Date(d).toLocaleString(undefined, { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }) : '');

const search = ref(props.filters.search || '');
const lowOnly = ref(props.filters.stock === 'low');
const category = ref(props.filters.category || '');
function applyFilters() {
  router.get('/products', { search: search.value || undefined, category: category.value || undefined, stock: lowOnly.value ? 'low' : undefined }, { preserveState: true });
}

// ─── Product form ──────────────────────────────────
const isModalOpen = ref(false);
const editingId = ref(null);
const saving = ref(false);
const errors = ref({});
const imageFile = ref(null);
const imagePreview = ref(null);
let variantKey = 0;

const blank = () => ({ name: '', sku: '', category: '', description: '', price: '', cost_price: '', stock: 0, is_active: true, track_stock: true, variants: [] });
const form = reactive(blank());

function addVariant() {
  form.variants.push({ key: variantKey++, id: null, name: '', sku: '', price: '', stock: 0, is_active: true });
}

function openCreateModal() {
  Object.assign(form, blank());
  editingId.value = null;
  errors.value = {};
  imageFile.value = null;
  imagePreview.value = null;
  isModalOpen.value = true;
}

function openEditModal(product) {
  Object.assign(form, {
    name: product.name,
    sku: product.sku || '',
    category: product.category || '',
    description: product.description || '',
    price: product.price,
    cost_price: product.cost_price ?? '',
    stock: product.stock,
    is_active: product.is_active,
    track_stock: product.track_stock,
    variants: product.variants.map((v) => ({ key: variantKey++, id: v.id, name: v.name, sku: v.sku || '', price: v.price ?? '', stock: v.stock, is_active: v.is_active })),
  });
  editingId.value = product.id;
  errors.value = {};
  imageFile.value = null;
  imagePreview.value = product.image_url || null;
  isModalOpen.value = true;
}

function closeModal() {
  isModalOpen.value = false;
}

function onImageSelect(e) {
  const file = e.target.files[0];
  if (!file) return;
  imageFile.value = file;
  imagePreview.value = URL.createObjectURL(file);
}

function submit() {
  const data = new FormData();
  data.append('name', form.name);
  data.append('sku', form.sku || '');
  data.append('description', form.description || '');
  data.append('price', form.price);
  data.append('category', form.category || '');
  data.append('cost_price', form.cost_price ?? '');
  data.append('is_active', form.is_active ? '1' : '0');
  data.append('track_stock', form.track_stock ? '1' : '0');
  if (form.track_stock && !form.variants.length && form.stock !== '' && form.stock !== null) data.append('stock', form.stock);
  form.variants.forEach((v, i) => {
    if (v.id) data.append(`variants[${i}][id]`, v.id);
    data.append(`variants[${i}][name]`, v.name);
    data.append(`variants[${i}][sku]`, v.sku || '');
    data.append(`variants[${i}][price]`, v.price ?? '');
    if (form.track_stock && v.stock !== '' && v.stock !== null) data.append(`variants[${i}][stock]`, v.stock);
    data.append(`variants[${i}][is_active]`, v.is_active ? '1' : '0');
  });
  if (imageFile.value) data.append('image', imageFile.value);
  if (editingId.value) data.append('_method', 'PUT');

  saving.value = true;
  router.post(editingId.value ? `/products/${editingId.value}` : '/products', data, {
    preserveScroll: true,
    onSuccess: () => closeModal(),
    onError: (e) => { errors.value = e; },
    onFinish: () => { saving.value = false; },
  });
}

// ─── Stock adjustment ──────────────────────────────
const stockProduct = ref(null);
const stockForm = useForm({ variant_id: null, type: 'restock', quantity: 1, note: '' });

function openStock(product) {
  stockForm.reset();
  stockForm.clearErrors();
  stockForm.variant_id = product.variants[0]?.id ?? null;
  stockProduct.value = product;
}

function submitStock() {
  stockForm.post(`/products/${stockProduct.value.id}/stock`, {
    preserveScroll: true,
    onSuccess: () => { stockProduct.value = null; },
  });
}

// ─── History ───────────────────────────────────────
const historyProduct = ref(null);
const history = ref([]);
const historyLoading = ref(false);
const historyError = ref('');

async function openHistory(product) {
  historyProduct.value = product;
  history.value = [];
  historyError.value = '';
  historyLoading.value = true;
  try {
    const data = await requestJson(`/products/${product.id}/movements`);
    history.value = data.movements || [];
  } catch (e) {
    historyError.value = t('inventory.historyFailed');
  } finally {
    historyLoading.value = false;
  }
}

// ─── Delete ────────────────────────────────────────
const productToDelete = ref(null);
function executeDeleteProduct() {
  router.delete(`/products/${productToDelete.value.id}`, {
    preserveScroll: true,
    onFinish: () => { productToDelete.value = null; },
  });
}
</script>
