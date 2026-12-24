<script setup lang="ts">
import { ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import { stopApi } from '@js/composables/games/stop/stopApi'
import { stopText } from '@js/composables/games/stop/stopText'
import { useStopLobby } from '@js/composables/games/stop/useStopLobby'
import StopPage from '@js/Components/games/Stop/StopPage.vue'
import StopPanel from '@js/Components/games/Stop/StopPanel.vue'
import type { StopLobbyRoom } from '@js/types/stop'

const props = defineProps<{
  canCreate: boolean
  uiLocale: string
  locales: string[]
  rooms: StopLobbyRoom[]
  limits: { rounds: { min: number; max: number; default: number }, round_seconds: { min: number; max: number; default: number } }
}>()

const t = stopText(props.uiLocale)
const localeLabel = (l: string): string => t(`lang.${l}`) === `lang.${l}` ? l : t(`lang.${l}`)
const INPUT = 'w-full rounded-lg border-2 bg-white p-2 text-base'
const code = ref('')
const title = ref('')
const rounds = ref(props.limits.rounds.default)
const seconds = ref(props.limits.round_seconds.default)
const locale = ref(props.locales.includes('es') ? 'es' : (props.locales[0] ?? 'en'))
const visibility = ref<'public' | 'private'>('public')
const rooms = ref<StopLobbyRoom[]>([...props.rooms])
const busy = ref(false)
const error = ref<string | null>(null)

/** Consulta completa de las salas abiertas (solo con la pestaña visible). Los avisos en vivo la mantienen al día entre consultas. */
async function refreshRooms(): Promise<void> {
  if (document.visibilityState !== 'visible') return
  const res = await stopApi.lobby()
  if (res.ok && res.data.rooms) rooms.value = res.data.rooms
}

// Avisos en tiempo real del lobby (canal privado) con sondeo de respaldo.
useStopLobby(rooms, refreshRooms)

async function joinRoom(room: StopLobbyRoom): Promise<void> {
  busy.value = true
  error.value = null
  const res = await stopApi.joinGame(room.game_id)
  busy.value = false
  if (res.ok && res.data.game_id) router.visit(`/stop/play/${res.data.game_id}`)
  else {
    error.value = res.data.message ?? t('lobby.joinFailed')
    void refreshRooms()
  }
}

async function join(): Promise<void> {
  busy.value = true
  error.value = null
  const res = await stopApi.join(code.value.trim())
  busy.value = false
  if (res.ok && res.data.game_id) router.visit(`/stop/play/${res.data.game_id}`)
  else error.value = res.data.message ?? t('lobby.joinFailed')
}

async function create(): Promise<void> {
  busy.value = true
  error.value = null
  const res = await stopApi.create({ title: title.value, rounds_count: rounds.value, round_seconds: seconds.value, locale: locale.value, visibility: visibility.value })
  if (res.ok && res.data.game_id) {
    busy.value = false
    router.visit(`/stop/play/${res.data.game_id}`)
  } else {
    busy.value = false
    error.value = res.data.message ?? t('lobby.createFailed')
  }
}
</script>

<template>
  <Head title="Stop" />
  <StopPage :home-label="t('home')">
    <p class="text-center text-lg text-amber-100">
      {{ t('lobby.intro') }}
    </p>
    <p v-if="error" role="alert" class="rounded-lg border-2 border-red-400 bg-red-500/20 p-3 text-red-100">
      {{ error }}
    </p>

    <StopPanel>
      <h2 class="mb-2 text-lg font-bold">
        {{ t('lobby.openRooms') }}
      </h2>
      <p v-if="rooms.length === 0" class="text-amber-100/70">
        {{ t('lobby.noRooms') }}
      </p>
      <ul class="flex flex-col gap-2">
        <li v-for="r in rooms" :key="r.game_id" class="flex flex-wrap items-center justify-between gap-2 rounded-xl bg-white/5 p-3">
          <div>
            <strong>{{ r.title }}</strong>
            <span class="ml-2 rounded-full bg-white/10 px-2 py-0.5 text-xs uppercase">{{ localeLabel(r.locale) }}</span>
            <div class="text-sm text-amber-100/70">
              {{ t('lobby.meta', { host: r.host, players: r.players, max: r.max_players, rounds: r.rounds, seconds: r.round_seconds }) }}
            </div>
          </div>
          <button class="rounded-lg bg-amber-400 px-4 py-2 font-black text-[#1f1030] disabled:opacity-50" :disabled="busy" @click="joinRoom(r)">
            {{ r.mine ? t('lobby.return') : t('lobby.enter') }}
          </button>
        </li>
      </ul>
    </StopPanel>

    <StopPanel>
      <form class="flex flex-col gap-2" @submit.prevent="join">
        <label for="stop-code" class="text-lg font-bold">{{ t('lobby.haveCode') }}</label>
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
          {{ t('lobby.enter') }}
        </button>
      </form>
    </StopPanel>

    <StopPanel v-if="canCreate" tone="success">
      <form class="flex flex-col gap-2" @submit.prevent="create">
        <h2 class="text-lg font-bold">
          {{ t('lobby.create') }}
        </h2>
        <label for="stop-title">{{ t('lobby.title') }}</label>
        <input
          id="stop-title"
          v-model="title"
          maxlength="120"
          :class="INPUT"
          required
        >
        <template v-if="locales.length > 1">
          <label for="stop-locale">{{ t('lobby.language') }}</label>
          <select id="stop-locale" v-model="locale" :class="INPUT">
            <option v-for="l in locales" :key="l" :value="l">
              {{ localeLabel(l) }}
            </option>
          </select>
        </template>
        <label for="stop-visibility">{{ t('lobby.visibility') }}</label>
        <select id="stop-visibility" v-model="visibility" :class="INPUT">
          <option value="public">
            {{ t('lobby.public') }}
          </option>
          <option value="private">
            {{ t('lobby.private') }}
          </option>
        </select>
        <div class="grid grid-cols-2 gap-2">
          <div>
            <label for="stop-rounds">{{ t('lobby.rounds') }}</label>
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
            <label for="stop-seconds">{{ t('lobby.seconds') }}</label>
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
          {{ t('lobby.createAndEnter') }}
        </button>
      </form>
    </StopPanel>
  </StopPage>
</template>
