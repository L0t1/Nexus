<template>
  <div class="min-h-screen mesh-gradient flex items-center justify-center p-4 relative overflow-hidden">
    <div class="absolute top-1/4 -left-32 w-96 h-96 rounded-full bg-nexus-600/8 blur-[100px] animate-float"></div>
    <div class="absolute bottom-1/4 -right-32 w-80 h-80 rounded-full bg-accent-cyan/6 blur-[100px] animate-float" style="animation-delay: 1.5s"></div>

    <div class="w-full max-w-[420px] animate-fade-in-scale">
      <div class="text-center mb-8">
        <h1 class="text-3xl font-bold text-gradient tracking-tight">Reset your password</h1>
        <p class="text-nexus-500 text-sm mt-2">Enter your account email and we will send you a reset link.</p>
      </div>

      <div class="glass-strong gradient-border rounded-2xl p-8">
        <div v-if="status" class="mb-5 p-3 rounded-xl bg-emerald-500/10 border border-emerald-500/20 text-emerald-400 text-sm text-center" role="status">
          {{ status }}
        </div>

        <form @submit.prevent="submit" class="space-y-5">
          <div>
            <label for="email" class="block text-xs font-semibold text-nexus-400 mb-2 uppercase tracking-wider">Email</label>
            <input id="email" v-model="form.email" type="email" required autofocus autocomplete="email" placeholder="you@business.com" class="input-premium" />
            <p v-if="form.errors.email" class="text-accent-rose text-xs mt-1.5">{{ form.errors.email }}</p>
          </div>
          <button type="submit" :disabled="form.processing" class="btn-primary w-full">
            {{ form.processing ? 'Sending...' : 'Send reset link' }}
          </button>
        </form>

        <div class="mt-6 pt-5 border-t border-white/[0.04] text-center">
          <Link href="/login" class="text-xs text-nexus-400 hover:text-nexus-300 font-medium transition-colors">Back to sign in</Link>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { Link, useForm } from '@inertiajs/vue3';

defineProps({ status: String });

const form = useForm({ email: '' });

function submit() {
  form.post('/forgot-password');
}
</script>
