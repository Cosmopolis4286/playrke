<script setup lang="ts">
import { ref, computed } from 'vue'
import backendClient from '@/js/plugins/axios'

/**
 * Segundo factor para cantar BINGO desde un enlace público de jugador
 * externo: confirmar los últimos 4 dígitos del teléfono registrado.
 * El teléfono completo nunca llega al navegador (solo `phoneMasked`).
 * Ver App\Services\Roles\Player\External\ExternalPlayerClaimVerifier.
 */
const props = defineProps<{
  apiBase: string
  phoneMasked: string | null
}>()

const emit = defineEmits<{ verified: [] }>()

const digits = ref('')
const loading = ref(false)
const error = ref<string | null>(null)

const canSubmit = computed(() => /^\d{4}$/.test(digits.value) && !loading.value)

function onInput(e: Event) {
  digits.value = (e.target as HTMLInputElement).value.replace(/\D/g, '').slice(0, 4)
}

async function submit() {
  if (!canSubmit.value) return
  loading.value = true
  error.value = null
  try {
    await backendClient.post(`${props.apiBase}/verify-claim`, { phone_last4: digits.value })
    emit('verified')
  } catch (err: unknown) {
    const res = (err as { response?: { data?: { message?: string } } }).response
    error.value = res?.data?.message ?? 'No se pudo verificar. Intenta de nuevo.'
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <form class="ecv" aria-live="polite" @submit.prevent="submit">
    <p class="ecv__text">
      <i class="fas fa-shield-halved" aria-hidden="true" />
      Para poder cantar <strong>BINGO</strong>, confirma los últimos 4 dígitos de tu teléfono
      <span v-if="phoneMasked">({{ phoneMasked }})</span>.
    </p>
    <div class="ecv__row">
      <input
        :value="digits"
        class="ecv__input"
        inputmode="numeric"
        autocomplete="off"
        maxlength="4"
        placeholder="0000"
        aria-label="Últimos 4 dígitos de tu teléfono"
        @input="onInput"
      >
      <button type="submit" class="ecv__btn" :disabled="!canSubmit">
        {{ loading ? 'Verificando…' : 'Confirmar' }}
      </button>
    </div>
    <p v-if="error" class="ecv__error" role="alert">{{ error }}</p>
  </form>
</template>

<style scoped>
.ecv {
  display: flex;
  flex-direction: column;
  gap: 8px;
  margin: 0 0 12px;
  padding: 12px 14px;
  border: 1px solid rgba(251, 191, 36, 0.45);
  border-radius: 12px;
  background: rgba(251, 191, 36, 0.1);
  color: #fef3c7;
  font-size: 0.9rem;
}
.ecv__text, .ecv__error { margin: 0; }
.ecv__error { color: #fca5a5; font-size: 0.85rem; }
.ecv__row { display: flex; gap: 8px; }
.ecv__input {
  width: 6.5rem;
  padding: 8px 10px;
  border: 1px solid rgba(255, 255, 255, 0.25);
  border-radius: 8px;
  background: rgba(0, 0, 0, 0.35);
  color: #fff;
  font-size: 1.1rem;
  letter-spacing: 0.3em;
  text-align: center;
}
.ecv__btn {
  padding: 8px 16px;
  border: 0;
  border-radius: 8px;
  background: #fbbf24;
  color: #1f2937;
  font-weight: 600;
  cursor: pointer;
}
.ecv__btn:disabled { opacity: 0.5; cursor: not-allowed; }
</style>
