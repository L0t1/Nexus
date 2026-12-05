<template>
  <AuthenticatedLayout :title="$t('settings.title')">
    <div class="max-w-3xl mx-auto space-y-6 animate-fade-in">
      <div><h2 class="text-2xl font-bold text-nexus-100">{{ $t('settings.title') }}</h2><p class="text-nexus-500 text-sm mt-1">{{ $t('settings.subtitle') }}</p></div>

      <!-- Business Profile -->
      <div class="glass-glow rounded-2xl overflow-hidden">
        <div class="px-6 py-4 border-b border-white/[0.04]"><h3 class="text-sm font-semibold text-nexus-200">{{ $t('settings.businessProfile') }}</h3></div>
        <form @submit.prevent="saveProfile" novalidate class="p-6 space-y-4">
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <label class="block text-xs font-semibold text-nexus-400 mb-1.5 uppercase tracking-wider">{{ $t('settings.businessName') }}</label>
              <input v-model="profileForm.business_name" :class="['input-premium', profileForm.errors.business_name ? 'border-accent-rose/50 focus:border-accent-rose' : '']" />
              <p v-if="profileForm.errors.business_name" class="mt-1 text-xs text-accent-rose">{{ profileForm.errors.business_name }}</p>
            </div>
            <div>
              <label class="block text-xs font-semibold text-nexus-400 mb-1.5 uppercase tracking-wider">{{ $t('settings.phone') }}</label>
              <input v-model="profileForm.phone" :class="['input-premium', profileForm.errors.phone ? 'border-accent-rose/50 focus:border-accent-rose' : '']" />
              <p v-if="profileForm.errors.phone" class="mt-1 text-xs text-accent-rose">{{ profileForm.errors.phone }}</p>
            </div>
            <div>
              <label class="block text-xs font-semibold text-nexus-400 mb-1.5 uppercase tracking-wider">{{ $t('settings.country') }}</label>
              <input v-model="profileForm.country" :class="['input-premium', profileForm.errors.country ? 'border-accent-rose/50 focus:border-accent-rose' : '']" />
              <p v-if="profileForm.errors.country" class="mt-1 text-xs text-accent-rose">{{ profileForm.errors.country }}</p>
            </div>
            <div>
              <label class="block text-xs font-semibold text-nexus-400 mb-1.5 uppercase tracking-wider">{{ $t('settings.city') }}</label>
              <input v-model="profileForm.city" :class="['input-premium', profileForm.errors.city ? 'border-accent-rose/50 focus:border-accent-rose' : '']" />
              <p v-if="profileForm.errors.city" class="mt-1 text-xs text-accent-rose">{{ profileForm.errors.city }}</p>
            </div>
            <div class="sm:col-span-2">
              <label class="block text-xs font-semibold text-nexus-400 mb-1.5 uppercase tracking-wider">{{ $t('settings.timezone') }}</label>
              <select v-model="profileForm.timezone" class="input-premium">
                <option v-for="tz in timezones" :key="tz" :value="tz">{{ tz }}</option>
              </select>
              <p class="mt-1 text-xs text-nexus-500">{{ $t('settings.timezoneHelp') }}</p>
              <p v-if="profileForm.errors.timezone" class="mt-1 text-xs text-accent-rose">{{ profileForm.errors.timezone }}</p>
            </div>
          </div>
          <div class="pt-2"><button type="submit" :disabled="profileForm.processing" class="btn-primary">{{ $t('settings.saveProfile') }}</button></div>
        </form>
      </div>

      <!-- Account -->
      <div class="glass rounded-2xl overflow-hidden">
        <div class="px-6 py-4 border-b border-white/[0.04]"><h3 class="text-sm font-semibold text-nexus-200">{{ $t('settings.account') }}</h3></div>
        <form @submit.prevent="saveAccount" novalidate class="p-6 space-y-4">
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <label class="block text-xs font-semibold text-nexus-400 mb-1.5 uppercase tracking-wider">{{ $t('settings.name') }}</label>
              <input v-model="accountForm.name" :class="['input-premium', accountForm.errors.name ? 'border-accent-rose/50 focus:border-accent-rose' : '']" />
              <p v-if="accountForm.errors.name" class="mt-1 text-xs text-accent-rose">{{ accountForm.errors.name }}</p>
            </div>
            <div>
              <label class="block text-xs font-semibold text-nexus-400 mb-1.5 uppercase tracking-wider">{{ $t('settings.email') }}</label>
              <input v-model="accountForm.email" type="email" :class="['input-premium', accountForm.errors.email ? 'border-accent-rose/50 focus:border-accent-rose' : '']" />
              <p v-if="accountForm.errors.email" class="mt-1 text-xs text-accent-rose">{{ accountForm.errors.email }}</p>
            </div>
          </div>
          <div>
            <label class="block text-xs font-semibold text-nexus-400 mb-1.5 uppercase tracking-wider">{{ $t('settings.currentPassword') }}</label>
            <input v-model="accountForm.current_password" type="password" autocomplete="current-password" :class="['input-premium sm:w-1/2', accountForm.errors.current_password ? 'border-accent-rose/50 focus:border-accent-rose' : '']" />
            <p v-if="accountForm.errors.current_password" class="mt-1 text-xs text-accent-rose">{{ accountForm.errors.current_password }}</p>
          </div>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <label class="block text-xs font-semibold text-nexus-400 mb-1.5 uppercase tracking-wider">{{ $t('settings.newPassword') }}</label>
              <input v-model="accountForm.password" type="password" :placeholder="$t('settings.passwordPlaceholder')" :class="['input-premium', accountForm.errors.password ? 'border-accent-rose/50 focus:border-accent-rose' : '']" />
              <p v-if="accountForm.errors.password" class="mt-1 text-xs text-accent-rose">{{ accountForm.errors.password }}</p>
            </div>
            <div>
              <label class="block text-xs font-semibold text-nexus-400 mb-1.5 uppercase tracking-wider">{{ $t('settings.confirmPassword') }}</label>
              <input v-model="accountForm.password_confirmation" type="password" :class="['input-premium', accountForm.errors.password_confirmation ? 'border-accent-rose/50 focus:border-accent-rose' : '']" />
            </div>
          </div>
          <div class="pt-2"><button type="submit" :disabled="accountForm.processing" class="btn-primary">{{ $t('settings.updateAccount') }}</button></div>
        </form>
      </div>

      <!-- Team Management -->
      <div class="glass rounded-2xl overflow-hidden relative">
        <div v-if="!hasMultiAgent" class="absolute inset-0 z-10 glass-strong backdrop-blur-md flex flex-col items-center justify-center p-6 text-center border border-white/10 shadow-2xl">
          <div class="w-12 h-12 rounded-xl bg-gradient-to-br from-accent-cyan to-accent-violet flex items-center justify-center text-white mb-3"><svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 6a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0zM4.501 20.118a7.5 7.5 0 0114.998 0A17.933 17.933 0 0112 21.75c-2.676 0-5.216-.584-7.499-1.632z" /></svg></div>
          <h3 class="text-lg font-bold text-nexus-100 mb-1">{{ $t('settings.teamLocked') }}</h3>
          <p class="text-xs text-nexus-400 max-w-sm mb-4">{{ $t('settings.teamLockedDesc') }}</p>
          <button @click="$inertia.visit('/subscription')" class="btn-primary py-2 px-4 text-xs">{{ $t('settings.unlockUpgrade') }}</button>
        </div>

        <div :class="['transition-all duration-500', !hasMultiAgent ? 'opacity-20 pointer-events-none blur-[2px] select-none' : '']">
          <div class="px-6 py-4 border-b border-white/[0.04] flex items-center justify-between">
            <div><h3 class="text-sm font-semibold text-nexus-200">{{ $t('settings.teamManagement') }}</h3><p class="text-xs text-nexus-500 mt-0.5">{{ $t('settings.inviteAgents') }}</p></div>
            <div v-if="teamLimit" class="text-[10px] font-bold uppercase tracking-wider px-2 py-1 rounded-md bg-white/5 text-nexus-400">{{ teamCount }}/{{ teamLimit }}</div>
          </div>
          <div class="p-6">
            <form @submit.prevent="inviteAgent" novalidate class="space-y-4 mb-6">
              <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div>
                  <input v-model="agentForm.name" :placeholder="$t('settings.namePlaceholder')" :class="['input-premium w-full', agentForm.errors.name ? 'border-accent-rose/50 focus:border-accent-rose' : '']" />
                  <p v-if="agentForm.errors.name" class="mt-1 text-[10px] text-accent-rose">{{ agentForm.errors.name }}</p>
                </div>
                <div>
                  <input v-model="agentForm.email" type="email" :placeholder="$t('settings.emailPlaceholder')" :class="['input-premium w-full', agentForm.errors.email ? 'border-accent-rose/50 focus:border-accent-rose' : '']" />
                  <p v-if="agentForm.errors.email" class="mt-1 text-[10px] text-accent-rose">{{ agentForm.errors.email }}</p>
                </div>
                <div>
                  <input v-model="agentForm.password" type="password" :placeholder="$t('settings.passwordFieldPlaceholder')" :class="['input-premium w-full', agentForm.errors.password ? 'border-accent-rose/50 focus:border-accent-rose' : '']" />
                  <p v-if="agentForm.errors.password" class="mt-1 text-[10px] text-accent-rose">{{ agentForm.errors.password }}</p>
                </div>
              </div>
              <div class="flex justify-end"><button type="submit" :disabled="agentForm.processing" class="btn-primary whitespace-nowrap">{{ $t('settings.inviteAgent') }}</button></div>
            </form>

            <div class="space-y-3">
              <div v-for="agent in agents" :key="agent.id" class="flex items-center justify-between p-3 rounded-xl bg-white/[0.02] border border-white/[0.04]">
                <div class="flex items-center gap-3">
                  <div class="w-8 h-8 rounded-lg bg-white/5 flex items-center justify-center text-xs font-bold text-nexus-300">{{ agent.name.charAt(0).toUpperCase() }}</div>
                  <div>
                    <div class="text-sm font-medium text-nexus-200">{{ agent.name }}</div>
                    <div class="text-xs text-nexus-500">{{ agent.email }}</div>
                  </div>
                </div>
                <button @click="removeAgent(agent)" class="text-xs text-accent-rose hover:bg-accent-rose/10 px-3 py-1.5 rounded-lg transition-colors">{{ $t('settings.removeAgent') }}</button>
              </div>
              <div v-if="!agents?.length" class="text-sm text-nexus-600 text-center py-4">{{ $t('settings.noAgents') }}</div>
            </div>
          </div>
        </div>
      </div>

      <ConfirmModal 
        :show="!!agentToDelete" 
        :title="$t('settings.removeAgent')" 
        :message="$t('settings.removeAgentConfirm') + ' ' + agentToDelete?.name + '? ' + $t('settings.removeAgentWarn')" 
        @close="agentToDelete = null" 
        @confirm="executeRemoveAgent" 
      />

      <!-- Channels -->
      <div class="glass gradient-border rounded-2xl overflow-hidden">
        <div class="px-6 py-5 flex items-center justify-between gap-4">
          <div>
            <h3 class="text-sm font-semibold text-nexus-200">{{ $t('settings.channelIntegration') }}</h3>
            <p class="text-xs text-nexus-500 mt-1">{{ $t('settings.channelDesc') }}</p>
            <p class="text-xs text-nexus-400 mt-2">{{ $t('settings.channelsConnected', { count: channelCount }) }}</p>
          </div>
          <Link href="/channels" class="btn-primary text-xs whitespace-nowrap">{{ $t('settings.manageChannels') }}</Link>
        </div>
      </div>
      <!-- Appearance -->
      <div class="glass rounded-2xl overflow-hidden">
        <div class="px-6 py-4 border-b border-white/[0.04]"><h3 class="text-sm font-semibold text-nexus-200">{{ $t('settings.appearance') }}</h3></div>
        <div class="p-6">
          <p class="text-xs text-nexus-500 mb-3">{{ $t('settings.appearanceDesc') }}</p>
          <div class="flex gap-3">
            <button @click="setTheme('dark')" :class="['flex-1 p-4 rounded-xl border transition-all text-center cursor-pointer', currentTheme === 'dark' ? 'border-nexus-500 bg-nexus-500/10' : 'border-white/[0.06] hover:border-white/[0.12]']">
              <div class="text-2xl mb-1">🌙</div>
              <div class="text-sm font-medium" :class="currentTheme === 'dark' ? 'text-nexus-200' : 'text-nexus-500'">{{ $t('theme.dark') }}</div>
            </button>
            <button @click="setTheme('light')" :class="['flex-1 p-4 rounded-xl border transition-all text-center cursor-pointer', currentTheme === 'light' ? 'border-nexus-500 bg-nexus-500/10' : 'border-white/[0.06] hover:border-white/[0.12]']">
              <div class="text-2xl mb-1">☀️</div>
              <div class="text-sm font-medium" :class="currentTheme === 'light' ? 'text-nexus-200' : 'text-nexus-500'">{{ $t('theme.light') }}</div>
            </button>
          </div>
        </div>
      </div>

      <!-- Language -->
      <div class="glass rounded-2xl overflow-hidden">
        <div class="px-6 py-4 border-b border-white/[0.04]"><h3 class="text-sm font-semibold text-nexus-200">{{ $t('settings.language') }}</h3></div>
        <div class="p-6">
          <p class="text-xs text-nexus-500 mb-3">{{ $t('settings.languageDesc') }}</p>
          <div class="flex gap-3">
            <button v-for="loc in availableLocales" :key="loc.code" @click="setLocale(loc.code)" :class="['flex-1 p-4 rounded-xl border transition-all text-center cursor-pointer', locale === loc.code ? 'border-nexus-500 bg-nexus-500/10' : 'border-white/[0.06] hover:border-white/[0.12]']">
              <div class="text-2xl mb-1">{{ loc.code === 'en' ? '🇬🇧' : '🇦🇱' }}</div>
              <div class="text-sm font-medium" :class="locale === loc.code ? 'text-nexus-200' : 'text-nexus-500'">{{ loc.name }}</div>
            </button>
          </div>
        </div>
      </div>

      <!-- Subscription -->
      <div class="glass rounded-2xl overflow-hidden">
        <div class="px-6 py-4 border-b border-white/[0.04]"><h3 class="text-sm font-semibold text-nexus-200">{{ $t('settings.subscription') }}</h3></div>
        <div class="p-6">
          <div class="flex items-center justify-between">
            <div><div class="text-xs text-nexus-500">{{ $t('settings.currentPlan') }}</div><div class="text-lg font-bold text-gradient capitalize mt-0.5">{{ auth?.merchant?.plan_name || 'Starter' }}</div></div>
            <button @click="$inertia.visit('/subscription')" class="btn-secondary text-xs">{{ $t('common.upgrade') }} →</button>
          </div>
        </div>
      </div>
    </div>
  </AuthenticatedLayout>
</template>

<script setup>
import { computed, ref } from 'vue';
import { usePage, useForm, router, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import { useTheme } from '@/composables/useTheme.js';
import { useI18n } from '@/i18n/index.js';

const { theme: currentTheme, setTheme } = useTheme();
const { locale, setLocale, getAvailableLocales } = useI18n();
const availableLocales = getAvailableLocales();

const page = usePage();
const auth = computed(() => page.props.auth);
const merchant = computed(() => page.props.merchant);
const agents = computed(() => page.props.agents || []);
const channelCount = computed(() => page.props.channelCount || 0);
const timezones = computed(() => page.props.timezones || []);
const teamLimit = computed(() => page.props.teamLimit);
const teamCount = computed(() => page.props.teamCount || 1);
const hasMultiAgent = computed(() => auth.value?.merchant?.features?.includes('team'));
const agentToDelete = ref(null);

const profileForm = useForm({ business_name: merchant.value?.business_name || '', phone: merchant.value?.phone || '', country: merchant.value?.country || '', city: merchant.value?.city || '', timezone: merchant.value?.timezone || auth.value?.merchant?.timezone || 'Europe/Belgrade' });
const accountForm = useForm({ name: auth.value?.user?.name || '', email: auth.value?.user?.email || '', current_password: '', password: '', password_confirmation: '' });
const agentForm = useForm({ name: '', email: '', password: '' });

function saveProfile() { profileForm.put('/settings/profile', { preserveScroll: true }); }
function saveAccount() { accountForm.put('/settings/account', { preserveScroll: true, onSuccess: () => accountForm.reset('current_password', 'password', 'password_confirmation') }); }

function inviteAgent() {
  agentForm.post('/settings/agents', {
    preserveScroll: true,
    onSuccess: () => agentForm.reset(),
  });
}

function removeAgent(agent) {
  agentToDelete.value = agent;
}

function executeRemoveAgent() {
  if (agentToDelete.value) {
    router.delete(`/settings/agents/${agentToDelete.value.id}`, { 
      preserveScroll: true,
      onSuccess: () => agentToDelete.value = null
    });
  }
}

</script>
