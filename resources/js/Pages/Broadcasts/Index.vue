<template>
  <AuthenticatedLayout :title="$t('pageTitles.broadcasts')">
    <div class="space-y-6 animate-fade-in max-w-4xl mx-auto">
      <div>
        <h2 class="text-2xl font-bold text-nexus-100">{{ $t('broadcasts.title') }}</h2>
        <p class="text-nexus-500 text-sm mt-1">{{ $t('broadcasts.audienceSubtitle') }}</p>
      </div>

      <div class="glass rounded-2xl p-5 border border-accent-amber/20 bg-accent-amber/[0.04]" role="note">
        <p class="text-sm font-semibold text-accent-amber">{{ $t('broadcasts.notAvailableTitle') }}</p>
        <p class="text-xs text-nexus-400 mt-1.5 leading-relaxed">{{ $t('broadcasts.notAvailableBody') }}</p>
      </div>

      <form @submit.prevent="apply" class="glass rounded-2xl p-6 space-y-5">
        <h3 class="text-sm font-semibold text-nexus-200">{{ $t('broadcasts.targetAudience') }}</h3>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div>
            <label for="b-city" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('broadcasts.city') }}</label>
            <select id="b-city" v-model="form.city" class="input-premium text-sm">
              <option value="">{{ $t('broadcasts.allCities') }}</option>
              <option v-for="city in cities" :key="city" :value="city">{{ city }}</option>
            </select>
          </div>
          <div>
            <label for="b-gender" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('broadcasts.gender') }}</label>
            <select id="b-gender" v-model="form.gender" class="input-premium text-sm">
              <option value="">{{ $t('broadcasts.allGenders') }}</option>
              <option value="male">{{ $t('broadcasts.male') }}</option>
              <option value="female">{{ $t('broadcasts.female') }}</option>
            </select>
          </div>
          <div>
            <label for="b-platform" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('broadcasts.platform') }}</label>
            <select id="b-platform" v-model="form.platform" class="input-premium text-sm">
              <option value="">{{ $t('broadcasts.allPlatforms') }}</option>
              <option v-for="p in platforms" :key="p.value" :value="p.value">{{ p.label }}</option>
            </select>
          </div>
          <div>
            <label for="b-min" class="block text-xs font-medium text-nexus-400 mb-1">{{ $t('broadcasts.loyalty') }}</label>
            <input id="b-min" v-model.number="form.min_orders" type="number" min="0" class="input-premium text-sm" :placeholder="$t('broadcasts.everyone')" />
            <p class="text-[11px] text-nexus-600 mt-1">{{ $t('broadcasts.loyaltyDesc') }}</p>
          </div>
        </div>
        <div class="flex justify-end">
          <button type="submit" class="btn-primary text-sm">{{ $t('broadcasts.countAudience') }}</button>
        </div>
      </form>

      <section class="grid grid-cols-1 sm:grid-cols-3 gap-4" aria-live="polite">
        <div class="glass rounded-2xl p-5">
          <p class="text-xs text-nexus-500">{{ $t('broadcasts.matching') }}</p>
          <p class="text-3xl font-bold text-nexus-100 mt-1">{{ audience.total }}</p>
        </div>
        <div class="glass rounded-2xl p-5">
          <p class="text-xs text-nexus-500">{{ $t('broadcasts.reachableNow') }}</p>
          <p class="text-3xl font-bold text-accent-emerald mt-1">{{ audience.open_window }}</p>
          <p class="text-[11px] text-nexus-600 mt-1">{{ $t('broadcasts.reachableHelp') }}</p>
        </div>
        <div class="glass rounded-2xl p-5">
          <p class="text-xs text-nexus-500 mb-2">{{ $t('broadcasts.byPlatform') }}</p>
          <ul class="space-y-1 text-sm">
            <li v-for="(n, p) in audience.by_platform" :key="p" class="flex justify-between text-nexus-300"><span>{{ platformLabel(p) }}</span><span class="font-semibold">{{ n }}</span></li>
            <li v-if="!audience.total" class="text-nexus-600 text-xs">—</li>
          </ul>
        </div>
      </section>
    </div>
  </AuthenticatedLayout>
</template>

<script setup>
import { reactive } from 'vue';
import { router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';

const props = defineProps({
  filters: { type: Object, default: () => ({}) },
  cities: { type: Array, default: () => [] },
  audience: { type: Object, default: () => ({ total: 0, by_platform: {}, open_window: 0 }) },
});

const platforms = [
  { value: 'whatsapp', label: 'WhatsApp' },
  { value: 'instagram', label: 'Instagram' },
  { value: 'facebook', label: 'Messenger' },
  { value: 'telegram', label: 'Telegram' },
  { value: 'webchat', label: 'Website chat' },
];
const platformLabel = (p) => platforms.find((x) => x.value === p)?.label || p;

const form = reactive({
  city: props.filters.city || '',
  gender: props.filters.gender || '',
  platform: props.filters.platform || '',
  min_orders: props.filters.min_orders || 0,
});

function apply() {
  const query = Object.fromEntries(Object.entries(form).filter(([, v]) => v !== '' && v !== 0 && v !== null));
  router.get('/broadcasts', query, { preserveState: true, preserveScroll: true, replace: true });
}
</script>
