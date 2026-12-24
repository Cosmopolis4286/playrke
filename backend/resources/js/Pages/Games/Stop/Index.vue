<script setup lang="ts">
import { ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import { stopApi } from '@js/composables/games/stop/stopApi'
import StopPage from '@js/Components/games/Stop/StopPage.vue'
import StopPanel from '@js/Components/games/Stop/StopPanel.vue'

const props = defineProps<{
  canCreate: boolean
  locales: string[]
  limits: { rounds: { min: number; max: number; default: number }, round_seconds: { min: number; max: number; default: number } }
}>()

const LOCALE_LABEL: Record<string, string> = { en: 'Inglés', es: 'Español' }
const INPUT = 'w-full rounded-lg border-2 bg-white p-2 text-base'
const code = ref('')
const title = ref('')
const rounds = ref(props.limits.rounds.default)
const seconds = ref(props.limits.round_seconds.default)
const locale = ref(props.locales.includes('es') ? 'es' : (props.locales[0] ?? 'en'))
const busy = ref(false)
const error = ref<string | null>(null)

async function join(): Promise<void> {
  busy.value = true
  error.value = null
  const res = await stopApi.join(code.value.trim())
  busy.value = false
  if (res.ok && res.data.game_id) router.visit(`/stop/play/${res.data.game_id}`)
  else error.value = res.data.message ?? 'No se pudo entrar a la sala.'
}

async function create(): Promise<void> {
  busy.value = true
  error.value = null
  const res = await stopApi.create({ title: title.value, rounds_count: rounds.value, round_seconds: seconds.value, locale: locale.value })
  if (res.ok && res.data.game_id) {
    await stopApi.join(res.data.code ?? '')
    busy.value = false
    router.visit(`/stop/play/${res.data.game_id}`)
  } else {
    busy.value = false
    error.value = res.data.message ?? 'No se pudo crear la sala.'
  }
}
</script>

<template>
  <Head title="Stop" />
  <StopPage>
    <p class="text-center text-lg text-amber-100">
      Escribe una palabra por categoría con la letra de la ronda. ¡El primero en terminar grita STOP!
    </p>
    <p v-if="error" role="alert" class="rounded-lg border-2 border-red-400 bg-red-500/20 p-3 text-red-100">
      {{ error }}
    </p>

    <StopPanel>
      <form class="flex flex-col gap-2" @submit.prevent="join">
        <label for="stop-code" class="text-lg font-bold">Tengo un código</label>
        <input
          id="stop-code"
          v-model="code"
          maxlength="12"
          autocomplete="off"
          :class="INPUT"
          class="text-center text-xl uppercase tracking-widest"
          required
        >
        <button class="rounded-xl bg-amber-400 p-3 text-lg font-black text-[#1f1030] disabled:opacity-50" :disabled="busy || !code.trim()">
          Entrar
        </button>
      </form>
    </StopPanel>

    <StopPanel v-if="canCreate" tone="success">
      <form class="flex flex-col gap-2" @submit.prevent="create">
        <h2 class="text-lg font-bold">
          Crear sala (gratis)
        </h2>
        <label for="stop-title">Título</label>
        <input
          id="stop-title"
          v-model="title"
          maxlength="120"
          :class="INPUT"
          required
        >
        <template v-if="locales.length > 1">
          <label for="stop-locale">Idioma de la sala</label>
          <select id="stop-locale" v-model="locale" :class="INPUT">
            <option v-for="l in locales" :key="l" :value="l">
              {{ LOCALE_LABEL[l] ?? l }}
            </option>
          </select>
        </template>
        <div class="grid grid-cols-2 gap-2">
          <div>
            <label for="stop-rounds">Rondas</label>
            <input
              id="stop-rounds"
              v-model.number="rounds"
              type="number"
              :min="limits.rounds.min"
              :max="limits.rounds.max"
              :class="INPUT"
            >
          </div>
          <div>
            <label for="stop-seconds">Segundos por ronda</label>
            <input
              id="stop-seconds"
              v-model.number="seconds"
              type="number"
              :min="limits.round_seconds.min"
              :max="limits.round_seconds.max"
              :class="INPUT"
            >
          </div>
        </div>
        <button class="rounded-xl bg-green-500 p-3 text-lg font-black text-[#0b2a14] disabled:opacity-50" :disabled="busy || !title.trim()">
          Crear y entrar
        </button>
      </form>
    </StopPanel>
  </StopPage>
</template>
