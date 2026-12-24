<script setup lang="ts">
import { ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import { stopApi } from '@js/composables/games/stop/stopApi'

const props = defineProps<{
  canCreate: boolean
  locales: string[]
  limits: { rounds: { min: number; max: number; default: number }, round_seconds: { min: number; max: number; default: number } }
}>()

const code = ref('')
const title = ref('')
const rounds = ref(props.limits.rounds.default)
const seconds = ref(props.limits.round_seconds.default)
const locale = ref(props.locales[0] ?? 'en')
const LOCALE_LABEL: Record<string, string> = { en: 'Inglés', es: 'Español' }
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
  <div class="mx-auto flex max-w-xl flex-col gap-6 p-4">
    <h1 class="text-2xl font-bold">
      Stop (Basta)
    </h1>
    <p v-if="error" role="alert" class="rounded bg-red-100 p-3 text-red-800">
      {{ error }}
    </p>

    <form class="flex flex-col gap-2 rounded border p-4" @submit.prevent="join">
      <label for="stop-code" class="font-semibold">Tengo un código</label>
      <input
        id="stop-code"
        v-model="code"
        maxlength="12"
        class="rounded border p-2 uppercase"
        required
      >
      <button class="rounded bg-blue-600 p-2 text-white disabled:opacity-50" :disabled="busy || !code.trim()">
        Entrar
      </button>
    </form>

    <form v-if="canCreate" class="flex flex-col gap-2 rounded border p-4" @submit.prevent="create">
      <h2 class="font-semibold">
        Crear sala (gratis)
      </h2>
      <label for="stop-title">Título</label>
      <input
        id="stop-title"
        v-model="title"
        maxlength="120"
        class="rounded border p-2"
        required
      >
      <label v-if="locales.length > 1" for="stop-locale">Idioma de la sala</label>
      <select
        v-if="locales.length > 1"
        id="stop-locale"
        v-model="locale"
        class="rounded border p-2"
      >
        <option v-for="l in locales" :key="l" :value="l">
          {{ LOCALE_LABEL[l] ?? l }}
        </option>
      </select>
      <label for="stop-rounds">Rondas</label>
      <input
        id="stop-rounds"
        v-model.number="rounds"
        type="number"
        :min="limits.rounds.min"
        :max="limits.rounds.max"
        class="rounded border p-2"
      >
      <label for="stop-seconds">Segundos por ronda</label>
      <input
        id="stop-seconds"
        v-model.number="seconds"
        type="number"
        :min="limits.round_seconds.min"
        :max="limits.round_seconds.max"
        class="rounded border p-2"
      >
      <button class="rounded bg-green-600 p-2 text-white disabled:opacity-50" :disabled="busy || !title.trim()">
        Crear y entrar
      </button>
    </form>
  </div>
</template>
