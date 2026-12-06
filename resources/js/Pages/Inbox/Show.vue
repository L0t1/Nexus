<template>
  <AuthenticatedLayout :title="$t('chat.title')">
    <div class="flex h-[calc(100vh-120px)] lg:h-[calc(100vh-140px)] gap-4 animate-fade-in">
      <!-- Chat area -->
      <div class="flex-1 glass-glow rounded-2xl flex flex-col overflow-hidden">
        <!-- Header -->
        <div class="px-5 py-3.5 border-b border-white/[0.04] flex flex-wrap items-center justify-between gap-3">
          <div class="flex items-center gap-3">
            <button @click="$inertia.visit('/inbox')" class="p-1.5 rounded-lg hover:bg-surface-hover text-nexus-500 hover:text-nexus-300 transition-all">
              <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7" /></svg>
            </button>
            <div class="w-10 h-10 rounded-xl bg-gradient-to-br from-nexus-500/30 to-accent-cyan/20 flex items-center justify-center text-sm font-bold text-nexus-200">
              {{ conversation.contact?.name?.[0]?.toUpperCase() || '?' }}
            </div>
            <div>
              <div class="text-sm font-semibold text-nexus-100">{{ conversation.contact?.name || $t('chat.unknown') }}</div>
              <div class="flex items-center gap-2 text-xs text-nexus-500">
                <PlatformIcon :platform="conversation.platform" class="w-3.5 h-3.5" />
                <span>{{ conversation.contact?.phone }}</span>
                <span v-if="conversation.contact?.city" class="opacity-50">·</span>
                <span v-if="conversation.contact?.city">{{ conversation.contact.city }}</span>
              </div>
              <div v-if="tags.length && conversation.contact" class="flex flex-wrap items-center gap-1 mt-1">
                <button v-for="tg in contactTags" :key="tg.id" type="button" @click="toggleTag(tg.id)" class="px-1.5 py-0.5 rounded text-[10px] font-medium" :style="{ color: tg.color, backgroundColor: tg.color + '1f' }" :aria-label="$t('chat.removeTag', { name: tg.name })">{{ tg.name }} ×</button>
                <select v-if="unusedTags.length" value="" @change="toggleTag($event.target.value); $event.target.value = ''" :aria-label="$t('chat.addTag')" class="bg-transparent text-[10px] text-nexus-500 hover:text-nexus-300 border border-dashed border-white/10 rounded px-1 py-0.5">
                  <option value="">+ {{ $t('chat.addTag') }}</option>
                  <option v-for="tg in unusedTags" :key="tg.id" :value="tg.id">{{ tg.name }}</option>
                </select>
              </div>
            </div>
          </div>
          <div class="flex items-center gap-1.5 sm:gap-2.5 flex-wrap">
            <button v-if="$page.props.auth?.user?.roles?.includes('admin')" @click="showDeleteModal = true" class="btn-secondary text-xs py-1.5 px-2 sm:px-3 flex items-center gap-1 sm:gap-1.5 text-red-500 hover:text-red-400 hover:bg-red-500/10 border-red-500/20">
              <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" /></svg>
              <span class="hidden sm:inline">{{ $t('chat.delete') }}</span>
            </button>
            <select :value="conversation.status" @change="setStatus($event.target.value)" :aria-label="$t('chat.status')" class="input-premium text-xs" style="width:auto;padding:0.375rem 1.75rem 0.375rem 0.625rem">
              <option v-for="s in ['active', 'pending', 'resolved', 'archived']" :key="s" :value="s">{{ $t('chat.status_' + s) }}</option>
            </select>
            <select :value="conversation.assigned_to ?? ''" @change="assign($event.target.value)" :aria-label="$t('chat.assignee')" class="input-premium text-xs" style="width:auto;max-width:10rem;padding:0.375rem 1.75rem 0.375rem 0.625rem">
              <option value="">{{ $t('chat.unassigned') }}</option>
              <option v-for="u in team" :key="u.id" :value="u.id">{{ u.id === $page.props.auth?.user?.id ? $t('chat.me', { name: u.name }) : u.name }}</option>
            </select>
            <button @click="toggleNotes" :class="['btn-secondary text-xs py-1.5 px-2 sm:px-3 flex items-center gap-1 sm:gap-1.5', showNotesPanel ? 'ring-1 ring-accent-amber/40' : '']" :title="$t('chat.notes')">
              <span>🗒️</span> <span class="hidden sm:inline">{{ $t('chat.notes') }}</span><span v-if="notes.length" class="text-[10px] text-accent-amber font-semibold">{{ notes.length }}</span>
            </button>
            <button @click="openManualOrder" class="btn-secondary text-xs py-1.5 px-2 sm:px-3 flex items-center gap-1 sm:gap-1.5">
              <span>✍️</span> <span class="hidden sm:inline">{{ $t('chat.manualOrder') }}</span>
            </button>
            <button v-if="$page.props.auth.merchant.features.includes('ai_extraction')" @click="openSmartOrder" class="btn-primary text-xs py-1.5 px-2 sm:px-3 flex items-center gap-1 sm:gap-1.5 bg-gradient-to-r from-accent-emerald to-accent-cyan border-none text-white shadow-lg shadow-accent-emerald/20 hover:shadow-accent-emerald/40">
              <span>✨</span> <span class="hidden sm:inline">{{ $t('chat.smartOrder') }}</span>
            </button>
            <button v-else @click="$inertia.visit('/subscription')" class="btn-primary text-xs py-1.5 px-3 flex items-center gap-1.5 bg-gradient-to-r from-accent-emerald to-accent-cyan border-none text-white shadow-lg shadow-accent-emerald/20 opacity-50 hover:shadow-none" title="Upgrade to unlock Smart Order">
              <span>🔒</span> {{ $t('chat.smartOrder') }}
            </button>
          </div>
        </div>

        <!-- Messages -->
        <div ref="messagesContainer" class="flex-1 overflow-y-auto p-5 space-y-3">
          <div v-for="msg in sortedMessages" :key="msg.id" :class="['flex', msg.direction === 'outbound' ? 'justify-end' : 'justify-start']">
            <div :class="['max-w-[85%] sm:max-w-[65%] px-4 py-3 text-sm', msg.direction === 'outbound' ? 'bubble-outbound text-white' : 'bubble-inbound text-nexus-200']">
              <!-- Media -->
              <template v-if="mediaSrc(msg)">
                <a v-if="(msg.type === 'image' || msg.type === 'sticker') && !mediaFailed[msg.id]" :href="mediaSrc(msg)" target="_blank" rel="noopener" class="block mb-2 -mx-1 -mt-1">
                  <img :src="mediaSrc(msg)" :alt="msg.body || $t('chat.image')" loading="lazy" class="rounded-lg max-w-full max-h-64 object-contain" @error="mediaFailed[msg.id] = true" />
                </a>
                <video v-else-if="msg.type === 'video'" :src="mediaSrc(msg)" controls preload="metadata" class="mb-2 rounded-lg max-w-full max-h-64"></video>
                <audio v-else-if="msg.type === 'audio'" :src="mediaSrc(msg)" controls preload="none" class="mb-2 max-w-full"></audio>
                <a v-else-if="msg.type === 'location'" :href="mediaSrc(msg)" target="_blank" rel="noopener" class="mb-2 inline-flex items-center gap-1.5 underline">📍 {{ $t('chat.openLocation') }}</a>
                <a v-else-if="msg.type === 'document'" :href="mediaSrc(msg)" target="_blank" rel="noopener" class="mb-2 inline-flex items-center gap-1.5 underline">📄 {{ msg.media?.filename || $t('chat.openFile') }}</a>
                <p v-if="mediaFailed[msg.id]" class="text-[11px] opacity-70">{{ $t('chat.mediaExpired') }}</p>
              </template>
              <p v-if="msg.body && !(msg.type === 'document' && msg.body === msg.media?.filename)" class="leading-relaxed whitespace-pre-line break-words">{{ msg.body }}</p>
              <div :class="['text-[10px] mt-1.5 flex items-center gap-1', msg.direction === 'outbound' ? 'text-white/50 justify-end' : 'text-nexus-600']">
                {{ formatTime(msg.created_at) }}
                <!-- AI-generated label -->
                <span v-if="msg.is_ai_generated" class="inline-flex items-center gap-0.5 px-1.5 py-0.5 rounded-md bg-accent-violet/20 text-accent-violet text-[9px] font-bold uppercase tracking-wide">
                  <svg class="w-2.5 h-2.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M9.813 15.904L9 18.75l-.813-2.846a4.5 4.5 0 00-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 003.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 003.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 00-3.09 3.09z" /></svg>
                  AI
                </span>
                <span v-if="msg.direction === 'outbound'">
                  <!-- Read: Double Blue -->
                  <svg v-if="msg.status === 'read'" class="w-3 h-3 text-accent-cyan" viewBox="0 0 16 16" fill="currentColor"><path d="M8.97 4.97a.75.75 0 0 1 1.07 1.05l-3.99 4.99a.75.75 0 0 1-1.08.02L2.324 8.384a.75.75 0 1 1 1.06-1.06l2.094 2.093L8.95 4.992zm-.92 5.14.92.92a.75.75 0 0 0 1.079-.02l3.992-4.99a.75.75 0 1 0-1.091-1.028L9.477 9.417l-.485-.486z"/></svg>
                  <!-- Delivered: Double Grey -->
                  <svg v-else-if="msg.status === 'delivered'" class="w-3 h-3" viewBox="0 0 16 16" fill="currentColor"><path d="M8.97 4.97a.75.75 0 0 1 1.07 1.05l-3.99 4.99a.75.75 0 0 1-1.08.02L2.324 8.384a.75.75 0 1 1 1.06-1.06l2.094 2.093L8.95 4.992zm-.92 5.14.92.92a.75.75 0 0 0 1.079-.02l3.992-4.99a.75.75 0 1 0-1.091-1.028L9.477 9.417l-.485-.486z"/></svg>
                  <!-- Failed -->
                  <span v-else-if="msg.status === 'failed'" class="font-semibold text-accent-rose">{{ $t('chat.notSent') }}</span>
                  <!-- Queued: clock -->
                  <svg v-else-if="msg.status === 'queued'" class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" :aria-label="$t('chat.sending')"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                  <!-- Logged: saved in Nexus only -->
                  <span v-else-if="msg.status === 'logged'" :title="$t('chat.loggedHelp')">{{ $t('chat.logged') }}</span>
                  <!-- Sent: Single Grey -->
                  <svg v-else class="w-3 h-3" viewBox="0 0 16 16" fill="currentColor"><path d="M10.97 4.97a.75.75 0 0 1 1.07 1.05l-3.99 4.99a.75.75 0 0 1-1.08.02L4.324 8.384a.75.75 0 1 1 1.06-1.06l2.094 2.093 3.473-4.425a.267.267 0 0 1 .02-.022z"/></svg>
                </span>
              </div>
              <div v-if="msg.direction === 'outbound' && msg.status === 'failed'" class="mt-2 rounded-lg bg-black/25 px-2.5 py-2 text-[11px] text-white/90 space-y-1.5" role="alert">
                <p>{{ msg.error || $t('chat.failedGeneric') }}</p>
                <button type="button" @click="retry(msg)" :disabled="retrying[msg.id]" class="font-semibold underline disabled:opacity-50">{{ $t('chat.retry') }}</button>
              </div>
              <!-- AI badge -->
              <div v-if="msg.ai_extraction" class="mt-3 px-3 py-2 rounded-xl bg-nexus-500/8 border border-nexus-500/15 text-xs space-y-0.5">
                <div class="text-nexus-400 font-semibold flex items-center gap-1 mb-1"><span>🤖</span> {{ $t('chat.aiDetected') }}</div>
                <div v-if="msg.ai_extraction.customer_name" class="text-nexus-300">{{ $t('chat.name') }}: {{ msg.ai_extraction.customer_name }}</div>
                <div v-if="msg.ai_extraction.phone_number" class="text-nexus-300">{{ $t('chat.phone') }}: {{ msg.ai_extraction.phone_number }}</div>
                <div v-if="msg.ai_extraction.city" class="text-nexus-300">{{ $t('chat.city') }}: {{ msg.ai_extraction.city }}</div>
                <div v-if="msg.ai_extraction.street_address" class="text-nexus-300">{{ $t('chat.address') }}: {{ msg.ai_extraction.street_address }}</div>
                <div v-if="msg.ai_extraction.product_intent" class="text-nexus-300">{{ $t('chat.product') }}: {{ msg.ai_extraction.product_intent }}</div>
                <div v-if="msg.ai_extraction.variant" class="text-nexus-300">{{ $t('chat.option') }}: {{ msg.ai_extraction.variant }}</div>
                <div v-if="msg.ai_extraction.quantity" class="text-nexus-300">{{ $t('chat.quantity') }}: {{ msg.ai_extraction.quantity }}</div>
                <div v-if="msg.ai_extraction.delivery_notes" class="text-nexus-300">{{ $t('chat.deliveryNotes') }}: {{ msg.ai_extraction.delivery_notes }}</div>
                <div v-if="msg.ai_extraction.missing_fields?.length" class="text-accent-amber pt-1">{{ $t('chat.missing') }}: {{ msg.ai_extraction.missing_fields.map(missingLabel).join(', ') }}</div>
                <div v-else-if="msg.ai_extraction.requires_confirmation" class="text-accent-amber pt-1">{{ $t('chat.checkClosely') }}</div>
              </div>
            </div>
          </div>
          <div v-if="!sortedMessages.length" class="flex flex-col items-center justify-center h-full text-nexus-700">
            <svg class="w-12 h-12 mb-3 opacity-30" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1"><path stroke-linecap="round" stroke-linejoin="round" d="M8.625 12a.375.375 0 11-.75 0 .375.375 0 01.75 0zm0 0H8.25m4.125 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zm0 0H12m4.125 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zm0 0h-.375M21 12c0 4.556-4.03 8.25-9 8.25a9.764 9.764 0 01-2.555-.337A5.972 5.972 0 015.41 20.97a5.969 5.969 0 01-.474-.065 4.48 4.48 0 00.978-2.025c.09-.457-.133-.901-.467-1.226C3.93 16.178 3 14.189 3 12c0-4.556 4.03-8.25 9-8.25s9 3.694 9 8.25z" /></svg>
            <span class="text-sm">{{ $t('chat.noMessages') }}</span>
          </div>
        </div>

        <!-- Reply -->
        <div class="px-5 py-3.5 border-t border-white/[0.04]">
          <!-- Template dropdown -->
          <Transition enter-active-class="transition ease-out duration-150" enter-from-class="opacity-0 translate-y-2" enter-to-class="opacity-100" leave-active-class="transition ease-in duration-100" leave-from-class="opacity-100" leave-to-class="opacity-0 translate-y-2">
            <div v-if="showTemplates && filteredTemplates.length" class="mb-2 glass-strong rounded-xl overflow-hidden border border-white/10 max-h-48 overflow-y-auto">
              <div v-for="(tpl, i) in filteredTemplates" :key="tpl.id" @click="insertTemplate(tpl)" :class="['px-4 py-2.5 cursor-pointer flex items-center gap-3 text-sm transition-colors', i === selectedTemplateIdx ? 'bg-nexus-500/15 text-nexus-100' : 'text-nexus-300 hover:bg-white/5']">
                <span class="font-mono text-xs text-accent-cyan shrink-0">{{ tpl.shortcut }}</span>
                <span class="truncate">{{ tpl.name }}</span>
                <span v-if="tpl.category" class="text-[9px] uppercase tracking-wider px-1.5 py-0.5 rounded-full bg-nexus-500/10 text-nexus-500 ml-auto shrink-0">{{ tpl.category }}</span>
              </div>
            </div>
          </Transition>
          <!-- Reply window (WhatsApp, Messenger, Instagram) -->
          <div v-if="windowNotice" class="mb-2.5 rounded-xl px-3.5 py-2.5 text-xs flex items-start gap-2" :class="windowNotice.closed ? 'bg-accent-rose/10 text-accent-rose border border-accent-rose/20' : 'bg-accent-amber/10 text-accent-amber border border-accent-amber/20'" role="status">
            <svg class="w-4 h-4 shrink-0 mt-px" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
            <span>{{ windowNotice.text }}</span>
          </div>
          <!-- Image preview strip -->
          <div v-if="replyImage" class="mb-2 flex items-center gap-2">
            <div class="relative w-16 h-16 rounded-lg overflow-hidden border border-white/[0.08]">
              <img :src="replyImagePreview" class="w-full h-full object-cover" />
              <button @click="clearReplyImage" class="absolute top-0.5 right-0.5 w-4 h-4 bg-black/60 rounded-full flex items-center justify-center text-white text-[10px] hover:bg-black/80">&times;</button>
            </div>
            <span class="text-xs text-nexus-500">{{ replyImage.name }}</span>
          </div>
          <form @submit.prevent="sendReply" class="flex gap-1 sm:gap-2 items-center">
            <label class="p-1.5 sm:p-2.5 rounded-xl text-nexus-500 hover:text-nexus-300 hover:bg-white/[0.04] cursor-pointer transition-colors shrink-0">
              <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M2.25 15.75l5.159-5.159a2.25 2.25 0 013.182 0l5.159 5.159m-1.5-1.5l1.409-1.409a2.25 2.25 0 013.182 0l2.909 2.909M3.75 21h16.5a1.5 1.5 0 001.5-1.5V6a1.5 1.5 0 00-1.5-1.5H3.75A1.5 1.5 0 002.25 6v13.5A1.5 1.5 0 003.75 21z" /></svg>
              <input type="file" accept="image/jpeg,image/png,image/webp,image/gif" @change="onReplyImageSelect" class="hidden" />
            </label>
            <textarea ref="replyBox" v-model="replyText" @input="onReplyInput(); growReply()" @keydown.tab.prevent="selectTemplate" @keydown.enter.exact.prevent="sendReply" rows="1" :placeholder="$t('chat.typePlaceholder')" class="input-premium flex-1 min-w-0 resize-none leading-snug" style="max-height:9rem"></textarea>
            <button v-if="aiDrafts" type="button" @click="suggestReply" :disabled="suggesting" class="p-1.5 sm:p-2.5 rounded-xl text-nexus-500 hover:text-accent-emerald hover:bg-accent-emerald/10 transition-colors shrink-0 disabled:opacity-40" :title="$t('chat.suggestReply')" :aria-label="$t('chat.suggestReply')">
              <svg v-if="!suggesting" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M9.813 15.904L9 18.75l-.813-2.846a4.5 4.5 0 00-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 003.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 003.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 00-3.09 3.09zM18.259 8.715L18 9.75l-.259-1.035a3.375 3.375 0 00-2.455-2.456L14.25 6l1.036-.259a3.375 3.375 0 002.455-2.456L18 2.25l.259 1.035a3.375 3.375 0 002.456 2.456L21.75 6l-1.035.259a3.375 3.375 0 00-2.456 2.456z" /></svg>
              <span v-else class="block w-5 h-5 rounded-full border-2 border-accent-emerald/30 border-t-accent-emerald animate-spin"></span>
            </button>
            <button type="button" @click="showScheduleModal = true" class="p-1.5 sm:p-2.5 rounded-xl text-nexus-500 hover:text-accent-amber hover:bg-accent-amber/10 transition-colors shrink-0" title="Schedule message">
              <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
            </button>
            <button type="submit" :disabled="!replyText.trim() && !replyImage" class="btn-primary px-2.5 sm:px-5 disabled:opacity-30 shrink-0" :aria-label="$t('chat.send')"><span class="hidden sm:inline">{{ $t('chat.send') }}</span><svg class="sm:hidden w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M6 12L3.269 3.126A59.768 59.768 0 0121.485 12 59.77 59.77 0 013.27 20.876L5.999 12zm0 0h7.5" /></svg></button>
          </form>
          <p v-if="draftNotice" :class="['mt-2 text-[11px]', draftNotice.error ? 'text-accent-rose' : 'text-accent-emerald']">{{ draftNotice.text }}</p>
          <!-- Scheduled messages indicator -->
          <div v-if="scheduledMessages.length" class="mt-2 flex items-center gap-2 text-[10px] text-accent-amber">
            <svg class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
            {{ scheduledMessages.length }} {{ $t('chat.scheduled') }}
          </div>
        </div>
      </div>

      <!-- Order Panel Overlay (Mobile) -->
      <div v-if="showOrderPanel" @click="showOrderPanel = false" class="fixed inset-0 bg-black/60 z-40 lg:hidden"></div>

      <!-- Order Panel -->
      <Transition enter-active-class="transition ease-out duration-200" enter-from-class="opacity-0 translate-x-full lg:translate-x-4" enter-to-class="opacity-100 translate-x-0" leave-active-class="transition ease-in duration-150" leave-from-class="opacity-100 translate-x-0" leave-to-class="opacity-0 translate-x-full lg:translate-x-4">
        <div v-if="showOrderPanel" class="fixed inset-y-0 right-0 w-full sm:w-96 z-50 glass-strong border-l border-white/[0.04] flex flex-col lg:static lg:z-auto lg:border-0 lg:glass-glow lg:rounded-2xl lg:h-full flex-shrink-0 shadow-2xl lg:shadow-none">
          <div class="px-5 py-3.5 border-b border-white/[0.04] flex items-center justify-between">
            <h3 class="text-sm font-semibold text-nexus-200 flex items-center gap-2"><span>📦</span> {{ $t('chat.orderDetails') }}</h3>
            <button @click="showOrderPanel = false" class="text-nexus-600 hover:text-nexus-300 transition-colors"><svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg></button>
          </div>
          <div class="flex-1 overflow-y-auto p-5">
            <OrderEditor :key="editorKey" :catalog="products" :initial="orderInitial" action="/orders" :extra="{ conversation_id: conversation.id, contact_id: conversation.contact?.id || null }" :coupons-enabled="couponsEnabled" @done="showOrderPanel = false" />
          </div>
        </div>
      </Transition>

      <!-- Notes Panel: internal, never sent to the customer -->
      <div v-if="showNotesPanel" @click="showNotesPanel = false" class="fixed inset-0 bg-black/60 z-40 lg:hidden"></div>
      <Transition enter-active-class="transition ease-out duration-200" enter-from-class="opacity-0 translate-x-full lg:translate-x-4" enter-to-class="opacity-100 translate-x-0" leave-active-class="transition ease-in duration-150" leave-from-class="opacity-100 translate-x-0" leave-to-class="opacity-0 translate-x-full lg:translate-x-4">
        <div v-if="showNotesPanel" class="fixed inset-y-0 right-0 w-full sm:w-96 z-50 glass-strong border-l border-white/[0.04] flex flex-col lg:static lg:z-auto lg:border-0 lg:glass-glow lg:rounded-2xl lg:h-full flex-shrink-0 shadow-2xl lg:shadow-none">
          <div class="px-5 py-3.5 border-b border-white/[0.04] flex items-center justify-between">
            <div>
              <h3 class="text-sm font-semibold text-nexus-200 flex items-center gap-2"><span>🗒️</span> {{ $t('chat.notes') }}</h3>
              <p class="text-[10px] text-nexus-600 mt-0.5">{{ $t('chat.notesHelp') }}</p>
            </div>
            <button @click="showNotesPanel = false" :aria-label="$t('common.close')" class="text-nexus-600 hover:text-nexus-300 transition-colors"><svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg></button>
          </div>
          <form @submit.prevent="addNote" class="p-4 border-b border-white/[0.04] space-y-2">
            <textarea v-model="noteText" rows="3" maxlength="2000" :placeholder="$t('chat.notePlaceholder')" class="input-premium text-sm resize-none" @keydown.enter.ctrl.prevent="addNote" @keydown.enter.meta.prevent="addNote"></textarea>
            <p v-if="noteError" class="text-xs text-accent-rose">{{ noteError }}</p>
            <div class="flex justify-end"><button type="submit" :disabled="!noteText.trim() || savingNote" class="btn-primary text-xs py-1.5 px-3 disabled:opacity-50">{{ $t('chat.addNote') }}</button></div>
          </form>
          <div class="flex-1 overflow-y-auto p-4 space-y-3">
            <div v-for="note in notes" :key="note.id" class="rounded-xl bg-accent-amber/[0.06] border border-accent-amber/15 p-3">
              <p class="text-sm text-nexus-200 whitespace-pre-line break-words">{{ note.body }}</p>
              <div class="mt-2 flex items-center justify-between text-[10px] text-nexus-600">
                <span>{{ note.author?.name || $t('chat.formerMember') }} · {{ formatNoteTime(note.created_at) }}</span>
                <button v-if="canDeleteNote(note)" @click="deleteNote(note)" class="hover:text-accent-rose transition-colors">{{ $t('chat.delete') }}</button>
              </div>
            </div>
            <p v-if="!notes.length" class="text-xs text-nexus-600 text-center py-6">{{ $t('chat.noNotes') }}</p>
          </div>
        </div>
      </Transition>
      <!-- Delete Confirm Modal -->
      <ConfirmModal 
        :show="showDeleteModal" 
        :title="$t('chat.deleteChat')" 
        :message="$t('chat.deleteChatMessage')" 
        @close="showDeleteModal = false" 
        @confirm="confirmDelete" 
      />

      <!-- Schedule Message Modal -->
      <Transition enter-active-class="transition ease-out duration-200" enter-from-class="opacity-0" enter-to-class="opacity-100" leave-active-class="transition ease-in duration-150" leave-from-class="opacity-100" leave-to-class="opacity-0">
        <div v-if="showScheduleModal" class="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div @click="showScheduleModal = false" class="absolute inset-0 bg-black/60"></div>
          <div class="relative glass-strong rounded-2xl p-6 w-full max-w-md border border-white/10 shadow-2xl">
            <h3 class="text-base font-bold text-nexus-100 mb-4">{{ $t('chat.scheduleMessage') }}</h3>
            <form @submit.prevent="scheduleMessage" novalidate class="space-y-4">
              <div>
                <label class="block text-xs font-semibold text-nexus-400 mb-1.5 uppercase tracking-wider">{{ $t('chat.message') }}</label>
                <textarea v-model="scheduleForm.body" rows="3" class="input-premium py-2.5 text-sm resize-none" :placeholder="$t('chat.messagePlaceholder')"></textarea>
              </div>
              <div>
                <label class="block text-xs font-semibold text-nexus-400 mb-1.5 uppercase tracking-wider">{{ $t('chat.sendAt') }}</label>
                <input v-model="scheduleForm.scheduled_at" type="datetime-local" class="input-premium" />
              </div>
              <div class="flex justify-end gap-2 pt-2">
                <button type="button" @click="showScheduleModal = false" class="btn-secondary text-sm px-4 py-2">{{ $t('common.cancel') }}</button>
                <button type="submit" class="btn-primary text-sm px-4 py-2 flex items-center gap-2">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                  {{ $t('chat.schedule') }}
                </button>
              </div>
            </form>
          </div>
        </div>
      </Transition>
    </div>
  </AuthenticatedLayout>
</template>

<script setup>
import { ref, reactive, computed, onMounted, onUnmounted, nextTick, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PlatformIcon from '@/Components/PlatformIcon.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import OrderEditor from '@/Components/OrderEditor.vue';
import { requestJson } from '@/lib/http';
import { useI18n } from '@/i18n/index.js';

const { t } = useI18n();

const props = defineProps({
  conversation: { type: Object, required: true },
  replyWindow: { type: Object, default: null },
  messages: { type: Object, default: () => ({ data: [] }) },
  orders: { type: Array, default: () => [] },
  products: { type: Array, default: () => [] },
  couponsEnabled: { type: Boolean, default: false },
  templates: { type: Array, default: () => [] },
  scheduledMessages: { type: Array, default: () => [] },
  notes: { type: Array, default: () => [] },
  team: { type: Array, default: () => [] },
  tags: { type: Array, default: () => [] },
});

// Tags belong to the customer, so they show on every conversation with them.
const contactTags = computed(() => props.conversation.contact?.tags || []);
const unusedTags = computed(() => props.tags.filter((tg) => !contactTags.value.some((c) => c.id === tg.id)));
function toggleTag(id) {
  if (!id || !props.conversation.contact) return;
  router.post(`/contacts/${props.conversation.contact.id}/tag`, { tag_id: Number(id) }, { preserveScroll: true, only: ['conversation', 'flash'] });
}

const messagesContainer = ref(null);
let pollingInterval = null;
let clockTimer = null;
const now = ref(Date.now());
const mediaFailed = reactive({});
const retrying = reactive({});

// Provider files that need the channel token are streamed through Nexus.
function mediaSrc(msg) {
  const m = msg.media;
  if (!m) return null;
  if (m.url) return m.url;
  if (m.whatsapp_media_id || m.telegram_file_id) return `/inbox/media/${msg.id}`;
  return null;
}

function retry(msg) {
  retrying[msg.id] = true;
  router.post(`/inbox/messages/${msg.id}/retry`, {}, {
    preserveScroll: true,
    onFinish: () => { delete retrying[msg.id]; },
  });
}

function duration(ms) {
  const mins = Math.max(1, Math.round(ms / 60000));
  if (mins < 60) return t('chat.minutes', { n: mins });
  const h = Math.floor(mins / 60);
  return mins % 60 && h < 10 ? t('chat.hoursMinutes', { h, m: mins % 60 }) : t('chat.hours', { n: h });
}

const windowNotice = computed(() => {
  const w = props.replyWindow;
  if (!w) return null;
  const platform = props.conversation.platform;
  if (!w.closes_at || !w.open) {
    return { closed: true, text: platform === 'whatsapp' ? t('chat.windowClosedWhatsapp') : t('chat.windowClosedMeta') };
  }
  const left = new Date(w.closes_at).getTime() - now.value;
  if (left <= 0) {
    return { closed: true, text: platform === 'whatsapp' ? t('chat.windowClosedWhatsapp') : t('chat.windowClosedMeta') };
  }
  if (left < 3 * 3600 * 1000) return { closed: false, text: t('chat.windowClosing', { time: duration(left) }) };
  return null;
});

onMounted(() => {
  scrollToBottom();
  
  // Refresh every 4 seconds while the tab is visible. Scroll only when a
  // new message arrives and the agent is already near the bottom.
  pollingInterval = setInterval(() => {
    if (document.hidden) return;
    const lastId = props.messages?.data?.[0]?.id;
    const el = messagesContainer.value;
    const nearBottom = el ? el.scrollHeight - el.scrollTop - el.clientHeight < 120 : true;
    router.reload({
      only: ['messages', 'orders', 'replyWindow', 'conversation', 'notes'],
      preserveScroll: true,
      preserveState: true,
      onSuccess: () => {
        if (props.messages?.data?.[0]?.id !== lastId && nearBottom) nextTick(() => scrollToBottom());
      },
    });
  }, 4000);
  clockTimer = setInterval(() => { now.value = Date.now(); }, 60000);
});

onUnmounted(() => {
  if (pollingInterval) clearInterval(pollingInterval);
  if (clockTimer) clearInterval(clockTimer);
});

const replyText = ref('');
const replyImage = ref(null);
const replyImagePreview = ref(null);
const showOrderPanel = ref(false);

function onReplyImageSelect(e) {
  const file = e.target.files[0];
  if (!file) return;
  replyImage.value = file;
  replyImagePreview.value = URL.createObjectURL(file);
}

function clearReplyImage() {
  replyImage.value = null;
  replyImagePreview.value = null;
}
const showDeleteModal = ref(false);
const showScheduleModal = ref(false);
const showTemplates = ref(false);
const filteredTemplates = ref([]);
const selectedTemplateIdx = ref(0);
const scheduleForm = reactive({ body: '', scheduled_at: '' });

const editorKey = ref(0);
const orderInitial = ref({});

const sortedMessages = computed(() => [...(props.messages?.data || [])].reverse());

function contactDefaults() {
  const c = props.conversation.contact || {};
  return { customer_name: c.name || '', customer_phone: c.phone || '', shipping_city: c.city || '', payment_method: 'cod', shipping_cost: 0 };
}

function openManualOrder() {
  orderInitial.value = contactDefaults();
  editorKey.value++;
  showOrderPanel.value = true;
}

const missingLabels = { customer_name: 'chat.name', phone_number: 'chat.phone', city: 'chat.city', street_address: 'chat.address', product_intent: 'chat.product' };
const missingLabel = (field) => (missingLabels[field] ? t(missingLabels[field]) : field);

// Prefill from the latest AI extraction. Staff check every field before saving.
function openSmartOrder() {
  const initial = contactDefaults();
  const latest = (props.messages?.data || []).find((m) => m.ai_extraction);
  if (latest) {
    const ai = latest.ai_extraction;
    if (ai.customer_name) initial.customer_name = ai.customer_name;
    if (ai.phone_number) initial.customer_phone = ai.phone_number;
    if (ai.city) initial.shipping_city = ai.city;
    if (ai.street_address) initial.shipping_street = ai.street_address;
    if (ai.delivery_notes) initial.shipping_notes = ai.delivery_notes;
    const intent = typeof ai.product_intent === 'string' && ai.product_intent !== 'Unknown Product' ? ai.product_intent.toLowerCase() : '';
    const match = intent ? props.products.find((p) => p.name.toLowerCase().includes(intent) || intent.includes(p.name.toLowerCase())) : null;
    initial.items = [match
      ? { product_id: match.id, qty: ai.quantity || 1, price: match.price }
      : { name: ai.product_intent && ai.product_intent !== 'Unknown Product' ? ai.product_intent : '', qty: ai.quantity || 1, price: '' }];
  }
  orderInitial.value = initial;
  editorKey.value++;
  showOrderPanel.value = true;
}

const page = usePage();

// ─── AI draft: written by the model, checked and sent by the agent ───
const replyBox = ref(null);
const suggesting = ref(false);
const draftNotice = ref(null);
const aiDrafts = computed(() => page.props.auth?.merchant?.features?.includes('ai_assist'));

function growReply() {
  const el = replyBox.value;
  if (!el) return;
  el.style.height = 'auto';
  el.style.height = Math.min(el.scrollHeight, 144) + 'px';
}

async function suggestReply() {
  if (suggesting.value) return;
  suggesting.value = true;
  draftNotice.value = null;
  try {
    const { draft } = await requestJson(`/inbox/${props.conversation.id}/suggest-reply`, { method: 'POST' });
    replyText.value = draft;
    draftNotice.value = { error: false, text: t('chat.draftReady') };
    nextTick(() => { growReply(); replyBox.value?.focus(); });
  } catch (e) {
    draftNotice.value = { error: true, text: e.message || t('chat.draftFailed') };
  } finally {
    suggesting.value = false;
  }
}

watch(replyText, (v) => { if (!v) { draftNotice.value = null; nextTick(growReply); } });

// ─── Teamwork: status, assignment, internal notes ───
const showNotesPanel = ref(false);
const noteText = ref('');
const noteError = ref('');
const savingNote = ref(false);

watch(showOrderPanel, (open) => { if (open) showNotesPanel.value = false; });

function toggleNotes() {
  showNotesPanel.value = !showNotesPanel.value;
  if (showNotesPanel.value) showOrderPanel.value = false;
}

function setStatus(status) {
  router.patch(`/inbox/${props.conversation.id}/status`, { status }, { preserveScroll: true, preserveState: true, only: ['conversation'] });
}

function assign(userId) {
  router.patch(`/inbox/${props.conversation.id}/assign`, { user_id: userId === '' ? null : Number(userId) }, { preserveScroll: true, preserveState: true, only: ['conversation', 'errors'] });
}

function addNote() {
  if (!noteText.value.trim() || savingNote.value) return;
  savingNote.value = true;
  noteError.value = '';
  router.post(`/inbox/${props.conversation.id}/notes`, { body: noteText.value }, {
    preserveScroll: true,
    preserveState: true,
    only: ['notes', 'errors'],
    onSuccess: () => { noteText.value = ''; },
    onError: (errors) => { noteError.value = errors.body || t('chat.noteFailed'); },
    onFinish: () => { savingNote.value = false; },
  });
}

function canDeleteNote(note) {
  const user = page.props.auth?.user;
  return user && (note.user_id === user.id || user.roles?.includes('admin'));
}

function deleteNote(note) {
  router.delete(`/inbox/notes/${note.id}`, { preserveScroll: true, preserveState: true, only: ['notes'] });
}

function formatNoteTime(d) {
  return d ? new Date(d).toLocaleString(undefined, { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }) : '';
}

function sendReply() {
  if (!replyText.value.trim() && !replyImage.value) return;

  const data = new FormData();
  if (replyText.value.trim()) data.append('body', replyText.value);
  if (replyImage.value) data.append('image', replyImage.value);

  router.post(`/inbox/${props.conversation.id}/reply`, data, {
    preserveScroll: true,
    onSuccess: () => { replyText.value = ''; clearReplyImage(); nextTick(() => scrollToBottom()); },
  });
}

function confirmDelete() {
  showDeleteModal.value = false;
  router.delete(`/inbox/${props.conversation.id}`);
}

function scrollToBottom() {
  if (messagesContainer.value) messagesContainer.value.scrollTop = messagesContainer.value.scrollHeight;
}

function formatTime(d) {
  return d ? new Date(d).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' }) : '';
}

onMounted(() => nextTick(() => scrollToBottom()));

// ── Template slash commands ──────────────────────────
function onReplyInput() {
  const text = replyText.value;
  if (text.startsWith('/')) {
    const search = text.slice(1).toLowerCase();
    filteredTemplates.value = props.templates.filter(t =>
      t.shortcut.slice(1).includes(search) || t.name.toLowerCase().includes(search)
    );
    showTemplates.value = filteredTemplates.value.length > 0;
    selectedTemplateIdx.value = 0;
  } else {
    showTemplates.value = false;
  }
}

function selectTemplate() {
  if (showTemplates.value && filteredTemplates.value.length) {
    insertTemplate(filteredTemplates.value[selectedTemplateIdx.value]);
  }
}

function insertTemplate(tpl) {
  // Replace variables
  let body = tpl.body;
  body = body.replace('{customer_name}', props.conversation.contact?.name || '');
  body = body.replace('{order_number}', '');
  body = body.replace('{tracking_number}', '');
  replyText.value = body;
  showTemplates.value = false;
  // Track usage
  requestJson(`/templates/${tpl.id}/use`, { method: 'POST' }).catch(() => {});
}

// ── Scheduled messages ──────────────────────────────
function scheduleMessage() {
  router.post('/scheduled-messages', {
    conversation_id: props.conversation.id,
    body: scheduleForm.body,
    // The picker gives local time; send an absolute time so the server's zone doesn't shift it.
    scheduled_at: scheduleForm.scheduled_at ? new Date(scheduleForm.scheduled_at).toISOString() : '',
  }, {
    preserveScroll: true,
    onSuccess: () => {
      showScheduleModal.value = false;
      scheduleForm.body = '';
      scheduleForm.scheduled_at = '';
    },
  });
}
</script>
