<script setup lang="ts">
import { computed, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { getRoute } from '@js/routes/triviaRoutes'

/** "Tengo un código": entrar a una sala (privada o no) con el código de invitación. */
const props = defineProps<{
  /** Error de validación o de bloqueo devuelto por el servidor. */
  error?: string | null
}>()

const code = ref('')
const sending = ref(false)

const canSubmit = computed(() => code.value.replace(/[^A-Za-z0-9]/g, '').length >= 4 && !sending.value)

function submit(): void {
  if (!canSubmit.value) return

  sending.value = true
  router.post(getRoute('joinCode'), { code: code.value }, {
    preserveScroll: true,
    onFinish: () => { sending.value = false }
  })
}
</script>

<template>
  <form class="mx-auto w-full max-w-md" @submit.prevent="submit">
    <label for="trivia-join-code" class="mb-1 block text-center text-[11px] font-black uppercase tracking-widest text-slate-300">
      ¿Tienes un código?
    </label>
    <div class="flex gap-2">
      <input
        id="trivia-join-code"
        v-model="code"
        type="text"
        inputmode="text"
        autocomplete="off"
        autocapitalize="characters"
        spellcheck="false"
        maxlength="16"
        placeholder="K7M3-9QXA"
        :aria-invalid="props.error ? 'true' : 'false'"
        aria-describedby="trivia-join-code-error"
        class="min-w-0 flex-1 rounded-full border-2 bg-[#03092a] px-4 py-2.5 text-center font-mono text-sm font-bold uppercase tracking-[0.2em] text-white placeholder-slate-600 focus:outline-none focus:ring-2 focus:ring-sky-400/30"
        :class="props.error ? 'border-red-400/70' : 'border-sky-500/40 focus:border-sky-400'"
      >
      <button
        type="submit"
        :disabled="!canSubmit"
        class="shrink-0 rounded-full bg-gradient-to-r from-violet-500 to-sky-500 px-5 text-sm font-black text-white transition hover:brightness-110 focus:outline-none focus-visible:ring-2 focus-visible:ring-cyan-300 disabled:cursor-not-allowed disabled:opacity-40"
      >
        Entrar
      </button>
    </div>
    <p id="trivia-join-code-error" class="mt-1 min-h-[1rem] text-center text-xs text-red-300" role="alert">
      {{ props.error }}
    </p>
  </form>
</template>
