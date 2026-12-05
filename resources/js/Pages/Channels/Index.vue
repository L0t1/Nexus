<template>
  <AuthenticatedLayout :title="$t('channels.title')">
    <div class="max-w-4xl mx-auto space-y-6 animate-fade-in">
      <div class="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-3">
        <div>
          <h2 class="text-2xl font-bold text-nexus-100">{{ $t('channels.title') }}</h2>
          <p class="text-nexus-500 text-sm mt-1">{{ $t('channels.subtitle') }}</p>
        </div>
        <div class="text-xs font-semibold px-3 py-1.5 rounded-lg bg-white/5 text-nexus-300 self-start sm:self-auto">
          <template v-if="limits.channels === null">{{ $t('channels.unlimited', { used: limits.used }) }}</template>
          <template v-else>{{ $t('channels.usage', { used: limits.used, limit: limits.channels }) }}</template>
        </div>
      </div>

      <!-- Connected channels -->
      <section class="glass rounded-2xl overflow-hidden" aria-labelledby="connected-heading">
        <div class="px-6 py-4 border-b border-white/[0.04]">
          <h3 id="connected-heading" class="text-sm font-semibold text-nexus-200">{{ $t('channels.connected') }}</h3>
        </div>
        <div v-if="channels.length" class="divide-y divide-white/[0.04]">
          <div v-for="channel in channels" :key="channel.id" class="px-6 py-4 flex items-start justify-between gap-4">
            <div class="flex items-start gap-3 min-w-0">
              <PlatformIcon :platform="channel.platform" class="w-6 h-6 flex-shrink-0 mt-0.5" />
              <div class="min-w-0">
                <div class="flex items-center gap-2 flex-wrap">
                  <span class="text-sm font-semibold text-nexus-100 truncate">{{ channel.label }}</span>
                  <span :class="statusClass(channel.status)" class="text-[10px] font-bold uppercase tracking-wider px-2 py-0.5 rounded-md">{{ $t('channels.status_' + channel.status) }}</span>
                </div>
                <div class="text-xs text-nexus-500 mt-0.5">
                  {{ channel.platform_label }}
                  <span v-if="channel.settings?.display_phone_number"> · {{ channel.settings.display_phone_number }}</span>
                  <span v-if="channel.settings?.username"> · @{{ channel.settings.username }}</span>
                </div>
                <p v-if="channel.last_error" class="text-xs text-accent-amber mt-1.5">{{ channel.last_error }}</p>
              </div>
            </div>
            <button @click="channelToRemove = channel" class="text-xs text-nexus-400 hover:text-accent-rose hover:bg-accent-rose/10 px-3 py-1.5 rounded-lg transition-colors flex-shrink-0">
              {{ $t('common.disconnect') }}
            </button>
          </div>
        </div>
        <div v-else class="px-6 py-10 text-center">
          <p class="text-sm text-nexus-400">{{ $t('channels.none') }}</p>
          <p class="text-xs text-nexus-500 mt-1">{{ $t('channels.noneHelp') }}</p>
        </div>
      </section>

      <div v-if="!limits.can_add" class="glass rounded-2xl p-4 flex items-center justify-between gap-4 border border-accent-amber/20">
        <p class="text-sm text-nexus-300">{{ $t('channels.limitReached') }}</p>
        <Link href="/subscription" class="btn-secondary text-xs whitespace-nowrap">{{ $t('common.upgrade') }}</Link>
      </div>

      <!-- Add a channel -->
      <section aria-labelledby="add-heading" class="space-y-4">
        <h3 id="add-heading" class="text-sm font-semibold text-nexus-300 px-1">{{ $t('channels.add') }}</h3>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
          <!-- Facebook & Instagram -->
          <div class="glass rounded-2xl p-5 flex flex-col">
            <div class="flex items-center gap-2 mb-2">
              <PlatformIcon platform="facebook" class="w-5 h-5" />
              <PlatformIcon platform="instagram" class="w-5 h-5" />
              <h4 class="text-sm font-semibold text-nexus-100">{{ $t('channels.metaTitle') }}</h4>
            </div>
            <p class="text-xs text-nexus-400 flex-1">{{ $t('channels.metaDesc') }}</p>
            <a v-if="meta.configured" href="/auth/meta" :class="['btn-primary text-xs mt-4 text-center', !limits.can_add && 'opacity-50 pointer-events-none']">{{ $t('channels.connectMeta') }}</a>
            <p v-else class="text-xs text-accent-amber mt-4">{{ $t('channels.metaNotConfigured') }}</p>
          </div>

          <!-- WhatsApp -->
          <div class="glass rounded-2xl p-5 flex flex-col">
            <div class="flex items-center gap-2 mb-2">
              <PlatformIcon platform="whatsapp" class="w-5 h-5" />
              <h4 class="text-sm font-semibold text-nexus-100">{{ $t('channels.waTitle') }}</h4>
            </div>
            <p class="text-xs text-nexus-400 flex-1">{{ $t('channels.waDesc') }}</p>
            <template v-if="meta.configured">
              <button v-if="meta.whatsapp_config_id" @click="launchWhatsAppSignup" :disabled="waConnecting || !limits.can_add" class="btn-primary text-xs mt-4 disabled:opacity-50">
                {{ waConnecting ? $t('channels.connecting') : $t('channels.connectWhatsApp') }}
              </button>
              <button @click="showManualWa = !showManualWa" class="text-xs text-nexus-400 hover:text-nexus-200 mt-3 text-left" :aria-expanded="showManualWa">
                {{ $t('channels.waManualToggle') }}
              </button>
              <form v-if="showManualWa" @submit.prevent="submitManualWa" class="mt-3 space-y-2" novalidate>
                <p class="text-[11px] text-nexus-500">{{ $t('channels.waManualHelp') }}</p>
                <input v-model="waForm.waba_id" inputmode="numeric" :placeholder="$t('channels.wabaId')" class="input-premium text-xs" :aria-label="$t('channels.wabaId')" />
                <input v-model="waForm.phone_number_id" inputmode="numeric" :placeholder="$t('channels.phoneNumberId')" class="input-premium text-xs" :aria-label="$t('channels.phoneNumberId')" />
                <input v-model="waForm.access_token" type="password" autocomplete="off" :placeholder="$t('channels.accessToken')" class="input-premium text-xs" :aria-label="$t('channels.accessToken')" />
                <p v-for="(err, key) in waForm.errors" :key="key" class="text-xs text-accent-rose">{{ err }}</p>
                <button type="submit" :disabled="waForm.processing || !limits.can_add" class="btn-secondary text-xs w-full disabled:opacity-50">{{ waForm.processing ? $t('channels.connecting') : $t('channels.verifyAndConnect') }}</button>
              </form>
            </template>
            <p v-else class="text-xs text-accent-amber mt-4">{{ $t('channels.metaNotConfigured') }}</p>
            <p v-if="waError" class="text-xs text-accent-rose mt-2" role="alert">{{ waError }}</p>
          </div>

          <!-- Telegram -->
          <div class="glass rounded-2xl p-5 flex flex-col">
            <div class="flex items-center gap-2 mb-2">
              <PlatformIcon platform="telegram" class="w-5 h-5" />
              <h4 class="text-sm font-semibold text-nexus-100">{{ $t('channels.tgTitle') }}</h4>
            </div>
            <p class="text-xs text-nexus-400 flex-1">{{ $t('channels.tgDesc') }}</p>
            <form v-if="telegramAvailable" @submit.prevent="submitTelegram" class="mt-4 space-y-2" novalidate>
              <input v-model="tgForm.bot_token" type="password" autocomplete="off" :placeholder="$t('channels.botToken')" class="input-premium text-xs" :aria-label="$t('channels.botToken')" />
              <p v-if="tgForm.errors.bot_token" class="text-xs text-accent-rose">{{ tgForm.errors.bot_token }}</p>
              <button type="submit" :disabled="tgForm.processing || !limits.can_add" class="btn-primary text-xs w-full disabled:opacity-50">{{ tgForm.processing ? $t('channels.connecting') : $t('channels.connectTelegram') }}</button>
            </form>
            <Link v-else href="/subscription" class="btn-secondary text-xs mt-4 text-center">{{ $t('channels.tgUpgrade') }}</Link>
          </div>

          <!-- Website chat entry -->
          <div class="glass rounded-2xl p-5 flex flex-col">
            <div class="flex items-center gap-2 mb-2">
              <PlatformIcon platform="webchat" class="w-5 h-5" />
              <h4 class="text-sm font-semibold text-nexus-100">{{ $t('channels.webTitle') }}</h4>
            </div>
            <p class="text-xs text-nexus-400 flex-1">{{ $t('channels.webDesc') }}</p>
            <button v-if="!webchat" @click="enableWebChat" class="btn-primary text-xs mt-4">{{ $t('channels.enableWebChat') }}</button>
            <a v-else href="#website-chat" class="btn-secondary text-xs mt-4 text-center">{{ $t('channels.configureWebChat') }}</a>
          </div>
        </div>
      </section>

      <!-- Website chat settings -->
      <section v-if="webchat" id="website-chat" class="glass-glow rounded-2xl overflow-hidden" aria-labelledby="webchat-heading">
        <div class="px-6 py-4 border-b border-white/[0.04] flex items-center justify-between">
          <h3 id="webchat-heading" class="text-sm font-semibold text-nexus-200">{{ $t('channels.webTitle') }}</h3>
          <label class="flex items-center gap-2 text-xs text-nexus-300 cursor-pointer">
            <input type="checkbox" v-model="webForm.is_active" class="rounded" />
            {{ $t('channels.webEnabled') }}
          </label>
        </div>
        <div class="p-6 grid grid-cols-1 lg:grid-cols-2 gap-6">
          <form @submit.prevent="saveWebChat" class="space-y-4" novalidate>
            <div>
              <label for="wc-title" class="block text-xs font-semibold text-nexus-400 mb-1.5 uppercase tracking-wider">{{ $t('channels.webWindowTitle') }}</label>
              <input id="wc-title" v-model="webForm.title" maxlength="60" class="input-premium" />
              <p v-if="webForm.errors.title" class="mt-1 text-xs text-accent-rose">{{ webForm.errors.title }}</p>
            </div>
            <div>
              <label for="wc-greeting" class="block text-xs font-semibold text-nexus-400 mb-1.5 uppercase tracking-wider">{{ $t('channels.webGreeting') }}</label>
              <textarea id="wc-greeting" v-model="webForm.greeting" rows="2" maxlength="300" class="input-premium"></textarea>
            </div>
            <div class="grid grid-cols-2 gap-4">
              <div>
                <label for="wc-color" class="block text-xs font-semibold text-nexus-400 mb-1.5 uppercase tracking-wider">{{ $t('channels.webColor') }}</label>
                <div class="flex items-center gap-2">
                  <input id="wc-color" v-model="webForm.accent_color" type="color" class="w-10 h-10 rounded-lg bg-transparent border border-white/10" />
                  <input v-model="webForm.accent_color" maxlength="7" class="input-premium font-mono text-xs" :aria-label="$t('channels.webColor')" />
                </div>
                <p v-if="webForm.errors.accent_color" class="mt-1 text-xs text-accent-rose">{{ webForm.errors.accent_color }}</p>
              </div>
              <div>
                <label for="wc-position" class="block text-xs font-semibold text-nexus-400 mb-1.5 uppercase tracking-wider">{{ $t('channels.webPosition') }}</label>
                <select id="wc-position" v-model="webForm.position" class="input-premium">
                  <option value="right">{{ $t('channels.right') }}</option>
                  <option value="left">{{ $t('channels.left') }}</option>
                </select>
              </div>
            </div>
            <label class="flex items-center gap-2 text-xs text-nexus-300 cursor-pointer">
              <input type="checkbox" v-model="webForm.collect_phone" class="rounded" />
              {{ $t('channels.webCollectPhone') }}
            </label>
            <div>
              <label for="wc-origins" class="block text-xs font-semibold text-nexus-400 mb-1.5 uppercase tracking-wider">{{ $t('channels.webOrigins') }}</label>
              <textarea id="wc-origins" v-model="originsText" rows="3" placeholder="https://myshop.com" class="input-premium font-mono text-xs"></textarea>
              <p class="mt-1 text-xs text-nexus-500">{{ $t('channels.webOriginsHelp') }}</p>
              <p v-for="(err, key) in originErrors" :key="key" class="mt-1 text-xs text-accent-rose">{{ err }}</p>
            </div>
            <button type="submit" :disabled="webForm.processing" class="btn-primary">{{ $t('common.save') }}</button>
          </form>

          <div class="space-y-4">
            <div>
              <div class="text-xs font-semibold text-nexus-400 mb-1.5 uppercase tracking-wider">{{ $t('channels.webPreview') }}</div>
              <div class="relative h-80 rounded-xl bg-white/[0.03] border border-white/[0.06] overflow-hidden" aria-hidden="true">
                <div :class="['absolute bottom-4 w-64 rounded-2xl shadow-2xl overflow-hidden bg-white text-slate-800', webForm.position === 'left' ? 'left-4' : 'right-4']" style="bottom: 76px">
                  <div class="px-4 py-3 text-white text-sm font-semibold" :style="{ background: webForm.accent_color }">{{ webForm.title || 'Chat' }}</div>
                  <div class="p-3 space-y-2 text-xs">
                    <div class="bg-slate-100 rounded-xl rounded-tl-sm px-3 py-2 max-w-[85%]">{{ webForm.greeting || '…' }}</div>
                    <div class="ml-auto text-white rounded-xl rounded-tr-sm px-3 py-2 max-w-[85%] w-fit" :style="{ background: webForm.accent_color }">{{ $t('channels.webPreviewCustomer') }}</div>
                  </div>
                  <div class="border-t border-slate-200 px-3 py-2 text-[11px] text-slate-400">{{ $t('channels.webPreviewInput') }}</div>
                </div>
                <div :class="['absolute bottom-4 w-12 h-12 rounded-full shadow-lg flex items-center justify-center text-white', webForm.position === 'left' ? 'left-4' : 'right-4']" :style="{ background: webForm.accent_color }">
                  <svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z" /></svg>
                </div>
              </div>
            </div>
            <div>
              <div class="flex items-center justify-between mb-1.5">
                <span class="text-xs font-semibold text-nexus-400 uppercase tracking-wider">{{ $t('channels.webSnippet') }}</span>
                <button @click="copySnippet" class="text-xs text-nexus-300 hover:text-nexus-100">{{ copied ? $t('channels.copied') : $t('channels.copy') }}</button>
              </div>
              <pre class="text-[11px] font-mono bg-black/30 rounded-xl p-3 overflow-x-auto text-nexus-300 whitespace-pre-wrap break-all">{{ snippet }}</pre>
              <p class="text-xs text-nexus-500 mt-1.5">{{ $t('channels.webSnippetHelp') }}</p>
              <a :href="'/channels/webchat/test'" target="_blank" rel="noopener" class="inline-block text-xs text-accent-cyan hover:underline mt-2">{{ $t('channels.webTest') }}</a>
            </div>
          </div>
        </div>
      </section>

      <p class="text-xs text-nexus-600 px-1">{{ $t('channels.webhookNote', { url: webhookUrls.meta }) }}</p>
    </div>

    <ConfirmModal
      :show="!!channelToRemove"
      :title="$t('channels.disconnectTitle')"
      :message="$t('channels.disconnectConfirm', { name: channelToRemove?.label || '' })"
      @close="channelToRemove = null"
      @confirm="disconnect"
    />
  </AuthenticatedLayout>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PlatformIcon from '@/Components/PlatformIcon.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import { requestJson } from '@/lib/http';

const props = defineProps({
  channels: { type: Array, default: () => [] },
  webchat: { type: Object, default: null },
  limits: { type: Object, required: true },
  meta: { type: Object, required: true },
  telegramAvailable: Boolean,
  webhookUrls: { type: Object, default: () => ({}) },
});

const channelToRemove = ref(null);
const showManualWa = ref(false);
const waConnecting = ref(false);
const waError = ref('');
const copied = ref(false);

const waForm = useForm({ waba_id: '', phone_number_id: '', access_token: '' });
const tgForm = useForm({ bot_token: '' });
const webForm = useForm({
  title: props.webchat?.settings?.title || '',
  greeting: props.webchat?.settings?.greeting || '',
  accent_color: props.webchat?.settings?.accent_color || '#6366f1',
  position: props.webchat?.settings?.position || 'right',
  collect_phone: props.webchat?.settings?.collect_phone ?? true,
  allowed_origins: props.webchat?.settings?.allowed_origins || [],
  is_active: props.webchat?.is_active ?? true,
});
const originsText = ref((props.webchat?.settings?.allowed_origins || []).join('\n'));
const originErrors = computed(() => Object.entries(webForm.errors).filter(([k]) => k.startsWith('allowed_origins')).map(([, v]) => v));

const snippet = computed(() => props.webchat
  ? `<script src="${props.webchat.script_url}" data-nexus-key="${props.webchat.key}" defer><\/script>`
  : '');

function statusClass(status) {
  return {
    connected: 'bg-accent-emerald/10 text-accent-emerald',
    action_required: 'bg-accent-amber/10 text-accent-amber',
    disconnected: 'bg-white/5 text-nexus-500',
  }[status] || 'bg-white/5 text-nexus-500';
}

function disconnect() {
  const channel = channelToRemove.value;
  if (!channel) return;
  router.delete(`/channels/${channel.id}`, { preserveScroll: true, onFinish: () => { channelToRemove.value = null; } });
}

function submitManualWa() {
  waForm.post('/channels/whatsapp', { preserveScroll: true, onSuccess: () => { waForm.reset(); showManualWa.value = false; } });
}

function submitTelegram() {
  tgForm.post('/channels/telegram', { preserveScroll: true, onSuccess: () => tgForm.reset() });
}

function enableWebChat() {
  router.post('/channels/webchat', {}, { preserveScroll: true });
}

function saveWebChat() {
  webForm.allowed_origins = originsText.value.split(/\s+/).map((o) => o.trim()).filter(Boolean);
  webForm.put(`/channels/${props.webchat.id}/webchat`, { preserveScroll: true });
}

async function copySnippet() {
  try {
    await navigator.clipboard.writeText(snippet.value);
    copied.value = true;
    setTimeout(() => { copied.value = false; }, 2000);
  } catch {
    copied.value = false;
  }
}

// ── WhatsApp Embedded Signup ──────────────────────────────────────────
// Meta posts the selected WhatsApp Business Account and phone number to the
// page while the popup is open; the authorization code arrives in the
// FB.login callback. Both are sent to the server together, and the server
// verifies them against the token before anything is stored.
let sessionInfo = { waba_id: null, phone_number_id: null };

function onMetaMessage(event) {
  if (!['https://www.facebook.com', 'https://web.facebook.com'].includes(event.origin)) return;
  try {
    const data = typeof event.data === 'string' ? JSON.parse(event.data) : event.data;
    if (data?.type !== 'WA_EMBEDDED_SIGNUP') return;
    if (data.event === 'FINISH' || data.event === 'FINISH_ONLY_WABA') {
      sessionInfo = { waba_id: data.data?.waba_id || null, phone_number_id: data.data?.phone_number_id || null };
    } else if (data.event === 'CANCEL') {
      waConnecting.value = false;
      waError.value = data.data?.error_message || '';
    }
  } catch {
    // Not a signup message.
  }
}

function loadFacebookSdk() {
  if (!props.meta.configured || !props.meta.whatsapp_config_id || document.getElementById('facebook-jssdk')) return;
  window.fbAsyncInit = () => {
    window.FB.init({ appId: props.meta.app_id, autoLogAppEvents: true, xfbml: false, version: props.meta.graph_version });
  };
  const script = document.createElement('script');
  script.id = 'facebook-jssdk';
  script.src = 'https://connect.facebook.net/en_US/sdk.js';
  script.async = true;
  script.defer = true;
  script.crossOrigin = 'anonymous';
  document.body.appendChild(script);
}

function launchWhatsAppSignup() {
  waError.value = '';
  if (!window.FB) {
    waError.value = 'Facebook could not be loaded. Check that pop-ups and third-party scripts are allowed, then try again.';
    return;
  }
  waConnecting.value = true;
  sessionInfo = { waba_id: null, phone_number_id: null };

  window.FB.login((response) => {
    const code = response?.authResponse?.code;
    if (!code) {
      waConnecting.value = false;
      return;
    }
    // Give the FINISH message a moment to arrive after the popup closes.
    setTimeout(async () => {
      try {
        await requestJson('/auth/whatsapp/callback', { method: 'POST', body: { code, ...sessionInfo } });
        router.reload({ only: ['channels', 'limits'] });
      } catch (e) {
        waError.value = e.data?.message || e.message;
      } finally {
        waConnecting.value = false;
      }
    }, 500);
  }, {
    config_id: props.meta.whatsapp_config_id,
    response_type: 'code',
    override_default_response_type: true,
    extras: { setup: {}, sessionInfoVersion: '3' },
  });
}

onMounted(() => {
  window.addEventListener('message', onMetaMessage);
  loadFacebookSdk();
});
onBeforeUnmount(() => window.removeEventListener('message', onMetaMessage));
</script>
