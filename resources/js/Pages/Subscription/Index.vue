<template>
  <AuthenticatedLayout :title="$t('subscription.title')">
    <div class="max-w-6xl mx-auto space-y-8 animate-fade-in">
      <div>
        <h2 class="text-2xl font-bold text-nexus-100">{{ $t('subscription.title') }}</h2>
        <p class="text-nexus-500 text-sm mt-1">{{ $t('subscription.subtitle') }}</p>
      </div>

      <!-- Current plan -->
      <section class="glass-glow rounded-2xl p-6" aria-labelledby="current-plan">
        <div class="flex flex-col md:flex-row md:items-start md:justify-between gap-4">
          <div>
            <div class="text-xs text-nexus-500 uppercase tracking-wider font-semibold">{{ $t('subscription.currentPlan') }}</div>
            <h3 id="current-plan" class="text-2xl font-bold text-gradient mt-1">{{ plan.name }}</h3>
            <p v-if="!plan.is_active && plan.subscribed_tier !== plan.tier" class="text-sm text-accent-amber mt-2">
              {{ $t('subscription.expired', { plan: planName(plan.subscribed_tier) }) }}
            </p>
            <p v-else-if="expiresAt" class="text-sm text-nexus-400 mt-2">
              {{ $t('subscription.renewsOrEnds', { date: formatDate(expiresAt), days: daysLeft }) }}
            </p>
          </div>
          <a :href="`mailto:${salesEmail}?subject=${encodeURIComponent('Nexus plan change')}`" class="btn-secondary text-sm self-start">{{ $t('subscription.changePlan') }}</a>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mt-6">
          <div v-for="meter in meters" :key="meter.key" class="rounded-xl bg-white/[0.03] border border-white/[0.05] p-4">
            <div class="text-xs text-nexus-500">{{ meter.label }}</div>
            <div class="text-lg font-bold text-nexus-100 mt-1">
              {{ meter.used }}<span class="text-sm text-nexus-500 font-medium"> / {{ meter.limit === null ? $t('subscription.unlimited') : meter.limit }}</span>
            </div>
            <div v-if="meter.limit" class="h-1.5 rounded-full bg-white/5 mt-2 overflow-hidden" role="progressbar" :aria-valuenow="meter.used" :aria-valuemax="meter.limit" :aria-label="meter.label">
              <div class="h-full rounded-full transition-all" :class="meter.percent >= 90 ? 'bg-accent-rose' : meter.percent >= 75 ? 'bg-accent-amber' : 'bg-accent-cyan'" :style="{ width: meter.percent + '%' }"></div>
            </div>
            <div v-if="meter.note" class="text-[11px] text-nexus-500 mt-2">{{ meter.note }}</div>
          </div>
        </div>
      </section>

      <!-- Plans -->
      <section aria-labelledby="plans-heading">
        <h3 id="plans-heading" class="text-sm font-semibold text-nexus-300 mb-4">{{ $t('subscription.comparePlans') }}</h3>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-5">
          <div v-for="p in plans" :key="p.key" :class="['rounded-2xl p-6 flex flex-col', p.key === plan.tier ? 'glass-glow border border-nexus-500/40' : 'glass']">
            <div class="flex items-center justify-between">
              <h4 class="text-lg font-bold text-nexus-100">{{ p.name }}</h4>
              <span v-if="p.key === plan.tier" class="text-[10px] font-bold uppercase tracking-wider px-2 py-1 rounded-md bg-nexus-500/15 text-nexus-300">{{ $t('subscription.yourPlan') }}</span>
            </div>
            <div class="mt-3">
              <span class="text-3xl font-bold text-nexus-100">€{{ p.price_eur }}</span>
              <span class="text-sm text-nexus-500"> / {{ $t('subscription.mo') }}</span>
            </div>
            <ul class="mt-5 space-y-2 text-sm text-nexus-300 flex-1">
              <li v-for="line in limitLines(p)" :key="line" class="flex gap-2"><span class="text-accent-cyan" aria-hidden="true">•</span>{{ line }}</li>
              <li v-for="f in newFeatures(p)" :key="f" class="flex gap-2"><span class="text-accent-emerald" aria-hidden="true">✓</span>{{ featureLabel(f) }}</li>
            </ul>
            <p v-if="previousPlan(p)" class="text-xs text-nexus-500 mt-4">{{ $t('subscription.everythingIn', { plan: previousPlan(p).name }) }}</p>
          </div>
        </div>
        <p class="text-xs text-nexus-500 mt-4">{{ $t('subscription.billingNote', { email: salesEmail }) }}</p>
      </section>
    </div>
  </AuthenticatedLayout>
</template>

<script setup>
import { computed } from 'vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { useI18n } from '@/i18n/index.js';

const props = defineProps({
  plan: { type: Object, required: true },
  plans: { type: Array, required: true },
  salesEmail: { type: String, default: '' },
});

const { t, te } = useI18n();

const expiresAt = computed(() => (props.plan.expires_at ? new Date(props.plan.expires_at) : null));
const daysLeft = computed(() => (expiresAt.value ? Math.max(0, Math.ceil((expiresAt.value - new Date()) / 86400000)) : 0));

function formatDate(d) {
  return d.toLocaleDateString(undefined, { day: '2-digit', month: 'short', year: 'numeric' });
}

function planName(key) {
  return props.plans.find((p) => p.key === key)?.name || key;
}

function percent(used, limit) {
  if (!limit) return 0;
  return Math.min(100, Math.round((used / limit) * 100));
}

const meters = computed(() => {
  const l = props.plan.limits;
  const u = props.plan.usage;
  return [
    { key: 'orders', label: t('subscription.ordersThisMonth'), used: u.orders_per_month, limit: l.orders_per_month, percent: percent(u.orders_per_month, l.orders_per_month) },
    { key: 'channels', label: t('subscription.channels'), used: u.channels, limit: l.channels, percent: percent(u.channels, l.channels) },
    { key: 'team', label: t('subscription.teamMembers'), used: u.team_members, limit: l.team_members, percent: percent(u.team_members, l.team_members) },
    {
      key: 'ai', label: t('subscription.aiCredits'), used: u.ai_credits_per_month, limit: l.ai_credits_per_month,
      percent: percent(u.ai_credits_per_month, l.ai_credits_per_month),
      note: u.ai_extra_credits > 0 ? t('subscription.extraCreditsLeft', { count: u.ai_extra_credits }) : t('subscription.resetsMonthly'),
    },
  ];
});

function limitLines(p) {
  const l = p.limits;
  const fmt = (v) => (v === null ? t('subscription.unlimited') : v.toLocaleString());
  return [
    t('subscription.limitOrders', { n: fmt(l.orders_per_month) }),
    t('subscription.limitChannels', { n: fmt(l.channels) }),
    t('subscription.limitTeam', { n: fmt(l.team_members) }),
    l.ai_credits_per_month ? t('subscription.limitAi', { n: fmt(l.ai_credits_per_month) }) : t('subscription.noAi'),
  ];
}

function previousPlan(p) {
  const i = props.plans.findIndex((x) => x.key === p.key);
  return i > 0 ? props.plans[i - 1] : null;
}

function newFeatures(p) {
  const prev = previousPlan(p);
  return prev ? p.features.filter((f) => !prev.features.includes(f)) : p.features;
}

function featureLabel(key) {
  return te(`planFeatures.${key}`) ? t(`planFeatures.${key}`) : key;
}
</script>
