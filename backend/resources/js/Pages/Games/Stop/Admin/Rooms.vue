<script setup lang="ts">
import { ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import { stopApi } from '@js/composables/games/stop/stopApi'
import { stopText } from '@js/composables/games/stop/stopText'
import StopPage from '@js/Components/games/Stop/StopPage.vue'
import StopPanel from '@js/Components/games/Stop/StopPanel.vue'

interface RoomPlayer { user_id: string; name: string; left: boolean }
interface OpenRoom {
  game_id: string
  title: string
  visibility: 'public' | 'private'
  status: 'waiting' | 'playing'
  round: number
  rounds: number
  host_id: string
  host: string
  players: RoomPlayer[]
}

const props = defineProps<{ rooms: OpenRoom[]; uiLocale: string }>()
const t = stopText(props.uiLocale)
const list = ref<OpenRoom[]>([...props.rooms])
const error = ref<string | null>(null)
/** Acción pendiente de confirmar (un segundo clic): `close:{juego}` o `remove:{juego}:{usuario}`. */
const confirming = ref<string | null>(null)

async function run(key: string, action: () => Promise<{ ok: boolean; data: { message?: string } }>, done: () => void): Promise<void> {
  if (confirming.value !== key) {
    confirming.value = key
    return
  }
  confirming.value = null
  error.value = null
  const res = await action()
  if (res.ok) done()
  else error.value = res.data.message ?? t('rooms.failed')
}

function closeRoom(room: OpenRoom): Promise<void> {
  return run(`close:${room.game_id}`, () => stopApi.adminCloseRoom(room.game_id), () => {
    list.value = list.value.filter((r) => r.game_id !== room.game_id)
  })
}

function removePlayer(room: OpenRoom, player: RoomPlayer): Promise<void> {
  return run(`remove:${room.game_id}:${player.user_id}`, () => stopApi.adminRemovePlayer(room.game_id, player.user_id), () => {
    room.players = room.status === 'waiting'
      ? room.players.filter((p) => p.user_id !== player.user_id)
      : room.players.map((p) => (p.user_id === player.user_id ? { ...p, left: true } : p))
  })
}
</script>

<template>
  <Head :title="`Stop · ${t('rooms.title')}`" />
  <StopPage width="medium" :home-label="t('home')">
    <template #aside>
      <a href="/stop/admin/metrics" class="text-sm font-bold text-amber-200 underline">{{ t('metrics.title') }}</a>
    </template>
    <h1 class="text-2xl font-bold">
      {{ t('rooms.title') }}
    </h1>
    <p v-if="error" role="alert" class="rounded-lg border-2 border-red-400 bg-red-500/20 p-3 text-red-100">
      {{ error }}
    </p>
    <StopPanel v-if="list.length === 0">
      {{ t('rooms.empty') }}
    </StopPanel>
    <StopPanel v-for="room in list" :key="room.game_id">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <strong class="text-lg">{{ room.title }}</strong>
          <div class="text-sm text-amber-100/70">
            {{ room.status === 'waiting' ? t('rooms.waiting') : t('rooms.playing', { round: room.round, rounds: room.rounds }) }}
            · {{ room.visibility === 'private' ? t('rooms.private') : t('rooms.public') }}
            · {{ t('rooms.host') }}: {{ room.host }}
          </div>
        </div>
        <button
          type="button"
          class="rounded-lg px-3 py-2 font-bold text-white"
          :class="confirming === `close:${room.game_id}` ? 'bg-red-800 ring-2 ring-red-300' : 'bg-red-600'"
          @click="closeRoom(room)"
        >
          {{ confirming === `close:${room.game_id}` ? t('rooms.sure') : t('rooms.close') }}
        </button>
      </div>
      <ul class="mt-3 flex flex-wrap gap-2">
        <li
          v-for="p in room.players"
          :key="p.user_id"
          class="flex items-center gap-2 rounded-full bg-white/10 px-3 py-1"
          :class="{ 'opacity-60': p.left }"
        >
          {{ p.name }}<span v-if="p.left" class="text-xs">({{ t('rooms.left') }})</span>
          <button
            v-if="p.user_id !== room.host_id && !p.left"
            type="button"
            class="rounded-full px-2 text-sm font-bold leading-6 text-white"
            :class="confirming === `remove:${room.game_id}:${p.user_id}` ? 'bg-red-800 ring-2 ring-red-300' : 'bg-red-600/80'"
            :aria-label="t('rooms.remove', { name: p.name })"
            @click="removePlayer(room, p)"
          >
            {{ confirming === `remove:${room.game_id}:${p.user_id}` ? t('rooms.sure') : '✕' }}
          </button>
        </li>
      </ul>
    </StopPanel>
  </StopPage>
</template>
