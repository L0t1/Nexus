<template>
  <div class="min-h-screen mesh-gradient flex items-center justify-center p-4 relative overflow-hidden">
    <div class="absolute top-1/4 -left-32 w-96 h-96 rounded-full bg-nexus-600/8 blur-[100px] animate-float"></div>
    <div class="absolute bottom-1/4 -right-32 w-80 h-80 rounded-full bg-accent-cyan/6 blur-[100px] animate-float" style="animation-delay: 1.5s"></div>

    <div class="w-full max-w-[420px] animate-fade-in-scale">
      <div class="text-center mb-8">
        <h1 class="text-3xl font-bold text-gradient tracking-tight">Choose a new password</h1>
      </div>

      <div class="glass-strong gradient-border rounded-2xl p-8">
        <form @submit.prevent="submit" class="space-y-5">
          <div>
            <label for="email" class="block text-xs font-semibold text-nexus-400 mb-2 uppercase tracking-wider">Email</label>
            <input id="email" v-model="form.email" type="email" required autocomplete="email" class="input-premium" />
            <p v-if="form.errors.email" class="text-accent-rose text-xs mt-1.5">{{ form.errors.email }}</p>
          </div>
          <div>
            <label for="password" class="block text-xs font-semibold text-nexus-400 mb-2 uppercase tracking-wider">New password</label>
            <input id="password" v-model="form.password" type="password" required autofocus autocomplete="new-password" class="input-premium" />
            <p v-if="form.errors.password" class="text-accent-rose text-xs mt-1.5">{{ form.errors.password }}</p>
          </div>
          <div>
            <label for="password_confirmation" class="block text-xs font-semibold text-nexus-400 mb-2 uppercase tracking-wider">Confirm new password</label>
            <input id="password_confirmation" v-model="form.password_confirmation" type="password" required autocomplete="new-password" class="input-premium" />
          </div>
          <button type="submit" :disabled="form.processing" class="btn-primary w-full">
            {{ form.processing ? 'Saving...' : 'Reset password' }}
          </button>
        </form>
      </div>
    </div>
  </div>
</template>

<script setup>
import { useForm } from '@inertiajs/vue3';

const props = defineProps({ token: String, email: String });

const form = useForm({
  token: props.token,
  email: props.email,
  password: '',
  password_confirmation: '',
});

function submit() {
  form.post('/reset-password', { onFinish: () => form.reset('password', 'password_confirmation') });
}
</script>
