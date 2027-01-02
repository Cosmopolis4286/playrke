<script setup lang="ts">
import { computed, onUnmounted, ref, watch } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import { stopApi } from '@js/composables/games/stop/stopApi'
import { stopText } from '@js/composables/games/stop/stopText'
import { useStopLobby, type LobbyView } from '@js/composables/games/stop/useStopLobby'
import StopPage from '@js/Components/games/Stop/StopPage.vue'
import StopPanel from '@js/Components/games/Stop/StopPanel.vue'
import StopStatsPanel from '@js/Components/games/Stop/StopStatsPanel.vue'
import type { StopInvitation, StopLiveRoom, StopLobbyMeta, StopLobbyRoom } from '@js/types/stop'

const props = defineProps<{
  /** Puede ver el formulario de crear sala (un jugador solo crea privadas). */
  canCreate: boolean
  /** Admin/superadmin: salas públicas y enlaces de administración. */
  isStaff: boolean
  playerRoomMaxPlayers: number
  uiLocale: string
  locales: string[]
  rooms: StopLobbyRoom[]
  lobbyMeta: StopLobbyMeta
  liveRooms: StopLiveRoom[]
  invitations: StopInvitation[]
  categoriesByLocale: Record<string, Array<{ slug: string; name: string; name_es: string }>>
  limits: { rounds: { min: number; max: number; default: number }, round_seconds: { min: number; max: number; default: number }, categories_per_round: { default: number } }
}>()

const t = stopText(props.uiLocale)
const localeLabel = (l: string): string => t(`lang.${l}`) === `lang.${l}` ? l : t(`lang.${l}`)
const INPUT = 'w-full rounded-lg border-2 bg-white p-2 text-base'
const code = ref('')
const title = ref('')
const rounds = ref(props.limits.rounds.default)
const seconds = ref(props.limits.round_seconds.default)
const locale = ref(props.locales.includes('es') ? 'es' : (props.locales[0] ?? 'en'))
/** Categorías disponibles en el idioma elegido; por defecto todas marcadas (no se envía nada = se sortean entre todas). */
const available = computed(() => props.categoriesByLocale[locale.value] ?? [])
const chosen = ref<string[]>(available.value.map((c) => c.slug))
watch(locale, () => { chosen.value = available.value.map((c) => c.slug) })
const perRound = computed(() => props.limits.categories_per_round?.default ?? 5)
const categoryLabel = (c: { name: string; name_es: string }): string => (props.uiLocale === 'es' ? c.name_es : c.name)
const selectionValid = computed(() => available.value.length === 0 || chosen.value.length >= perRound.value)
const visibility = ref<'public' | 'private'>(props.isStaff ? 'public' : 'private')
const view = ref<LobbyView>({ rooms: [...props.rooms], meta: { ...props.lobbyMeta } })
const invitations = ref<StopInvitation[]>([...props.invitations])
const live = ref<StopLiveRoom[]>([...props.liveRooms])
const search = ref('')
const filterLocale = ref('')
const page = ref(props.lobbyMeta.page)
const busy = ref(false)
const error = ref<string | null>(null)

let requestSeq = 0
let searchTimer: ReturnType<typeof setTimeout> | null = null
const filtering = computed(() => search.value.trim() !== '' || filterLocale.value !== '')

/** Consulta completa de las salas abiertas con la búsqueda, el idioma y la página actuales. */
async function loadRooms(): Promise<void> {
  const seq = ++requestSeq
  const res = await stopApi.lobby({ q: search.value.trim(), locale: filterLocale.value, page: page.value })
  if (seq !== requestSeq) return // ya salió una consulta más nueva: esta respuesta quedó vieja
  if (res.ok && res.data.rooms && res.data.meta) {
    view.value = { rooms: res.data.rooms, meta: res.data.meta }
    page.value = res.data.meta.page
    if (res.data.live) live.value = res.data.live
  }
}

/** Respaldo periódico: solo con la pestaña visible. Los avisos en vivo mantienen la lista al día entre consultas. */
async function refreshRooms(): Promise<void> {
  if (document.visibilityState !== 'visible') return
  await Promise.all([loadRooms(), loadInvitations()])
}

async function loadInvitations(): Promise<void> {
  const res = await stopApi.invitations()
  if (res.ok && res.data.invitations) invitations.value = res.data.invitations
}

async function answerInvitation(invitation: StopInvitation, accept: boolean): Promise<void> {
  busy.value = true
  error.value = null
  if (accept) {
    const joined = await stopApi.acceptInvitation(invitation.id)
    busy.value = false
    if (joined.ok && joined.data.game_id) {
      router.visit(`/stop/play/${joined.data.game_id}`)
      return
    }
    error.value = joined.data.message ?? t('lobby.invitationFailed')
    void loadInvitations()
    return
  }
  const res = await stopApi.declineInvitation(invitation.id)
  busy.value = false
  if (!res.ok) error.value = res.data.message ?? t('lobby.invitationFailed')
  void loadInvitations()
}

// Escribir en el buscador consulta al dejar de teclear 300 ms; cambiar de idioma, al instante. Ambos vuelven a la página 1.
watch(search, () => {
  if (searchTimer) clearTimeout(searchTimer)
  searchTimer = setTimeout(() => { page.value = 1; void loadRooms() }, 300)
})
watch(filterLocale, () => { page.value = 1; void loadRooms() })
onUnmounted(() => { if (searchTimer) clearTimeout(searchTimer) })

function goToPage(next: number): void {
  page.value = Math.min(Math.max(1, next), view.value.meta.last_page)
  void loadRooms()
}

// Avisos en tiempo real del lobby (canal privado) con sondeo de respaldo.
useStopLobby(view, () => !filtering.value && page.value === 1, refreshRooms)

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

const practiceBots = ref(2)
const practiceLevel = ref<'easy' | 'normal' | 'hard'>('normal')

async function practice(): Promise<void> {
  busy.value = true
  error.value = null
  const res = await stopApi.practice({ bots: practiceBots.value, level: practiceLevel.value, locale: locale.value })
  if (res.ok && res.data.game_id) router.visit(`/stop/play/${res.data.game_id}`)
  else {
    busy.value = false
    error.value = res.data.message ?? t('practice.failed')
  }
}

async function create(): Promise<void> {
  busy.value = true
  error.value = null
  const res = await stopApi.create({ title: title.value, rounds_count: rounds.value, round_seconds: seconds.value, locale: locale.value, visibility: visibility.value, ...(chosen.value.length < available.value.length ? { category_slugs: chosen.value } : {}) })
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
    <template v-if="isStaff" #aside>
      <span class="flex gap-3 text-sm font-bold text-amber-200">
        <a href="/stop/admin/metrics" class="underline">{{ t('metrics.title') }}</a>
        <a href="/stop/admin/words" class="underline">{{ t('metrics.words') }}</a>
        <a href="/stop/admin/rooms" class="underline">{{ t('rooms.link') }}</a>
      </span>
    </template>
    <p class="text-center text-lg text-amber-100">
      {{ t('lobby.intro') }}
    </p>
    <p v-if="error" role="alert" class="rounded-lg border-2 border-red-400 bg-red-500/20 p-3 text-red-100">
      {{ error }}
    </p>

    <StopPanel v-if="invitations.length" tone="success">
      <h2 class="mb-2 text-lg font-bold">
        {{ t('lobby.invitations') }}
      </h2>
      <ul class="flex flex-col gap-2">
        <li v-for="i in invitations" :key="i.id" class="flex flex-wrap items-center justify-between gap-2 rounded-xl bg-white/5 p-3">
          <div>
            <strong>{{ i.title }}</strong>
            <div class="text-sm text-amber-100/70">
              {{ t('lobby.invitedBy', { host: i.host, players: i.players, max: i.max_players, rounds: i.rounds, seconds: i.round_seconds }) }}
            </div>
          </div>
          <div class="flex gap-2">
            <button class="rounded-lg bg-amber-400 px-4 py-2 font-black text-[#1f1030] disabled:opacity-50" :disabled="busy" @click="answerInvitation(i, true)">
              {{ t('lobby.accept') }}
            </button>
            <button class="rounded-lg border-2 border-white/30 px-3 py-2 font-bold disabled:opacity-50" :disabled="busy" @click="answerInvitation(i, false)">
              {{ t('lobby.decline') }}
            </button>
          </div>
        </li>
      </ul>
    </StopPanel>

    <StopPanel>
      <h2 class="mb-2 text-lg font-bold">
        {{ t('lobby.openRooms') }}
      </h2>
      <div class="mb-3 flex flex-wrap gap-2">
        <label for="stop-search" class="sr-only">{{ t('lobby.search') }}</label>
        <input
          id="stop-search"
          v-model="search"
          type="search"
          maxlength="40"
          autocomplete="off"
          :placeholder="t('lobby.search')"
          :class="INPUT"
          class="min-w-0 basis-full sm:flex-1 sm:basis-0"
        >
        <template v-if="locales.length > 1">
          <label for="stop-filter-locale" class="sr-only">{{ t('lobby.language') }}</label>
          <select
            id="stop-filter-locale"
            v-model="filterLocale"
            :class="INPUT"
            class="w-full sm:w-auto"
          >
            <option value="">
              {{ t('lobby.allLanguages') }}
            </option>
            <option v-for="l in locales" :key="l" :value="l">
              {{ localeLabel(l) }}
            </option>
          </select>
        </template>
      </div>
      <p v-if="view.rooms.length === 0" class="text-amber-100/70">
        {{ filtering ? t('lobby.noResults') : t('lobby.noRooms') }}
      </p>
      <ul class="flex flex-col gap-2">
        <li v-for="r in view.rooms" :key="r.game_id" class="flex flex-wrap items-center justify-between gap-2 rounded-xl bg-white/5 p-3">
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
      <nav v-if="view.meta.last_page > 1" class="mt-3 flex items-center justify-between gap-2" aria-label="Paginación">
        <button class="rounded-lg bg-white/10 px-3 py-1 disabled:opacity-40" :disabled="view.meta.page <= 1" @click="goToPage(view.meta.page - 1)">
          {{ t('lobby.prev') }}
        </button>
        <span class="text-sm text-amber-100/80">
          {{ t('lobby.pageOf', { page: view.meta.page, pages: view.meta.last_page, total: view.meta.total }) }}
        </span>
        <button class="rounded-lg bg-white/10 px-3 py-1 disabled:opacity-40" :disabled="view.meta.page >= view.meta.last_page" @click="goToPage(view.meta.page + 1)">
          {{ t('lobby.next') }}
        </button>
      </nav>
    </StopPanel>

    <StopPanel v-if="live.length">
      <h2 class="mb-2 text-lg font-bold">
        {{ t('spectate.live') }}
      </h2>
      <ul class="flex flex-col gap-2">
        <li v-for="r in live" :key="r.game_id" class="flex flex-wrap items-center justify-between gap-2 rounded-xl bg-white/5 p-3">
          <div>
            <strong>{{ r.title }}</strong>
            <span class="ml-2 rounded-full bg-white/10 px-2 py-0.5 text-xs uppercase">{{ localeLabel(r.locale) }}</span>
            <div class="text-sm text-amber-100/70">
              {{ t('spectate.meta', { host: r.host, players: r.players, round: r.round, rounds: r.rounds }) }}
            </div>
          </div>
          <a :href="`/stop/play/${r.game_id}`" class="rounded-lg px-4 py-2 font-black" :class="r.mine ? 'bg-amber-400 text-[#1f1030]' : 'border-2 border-sky-300/60 text-sky-100'">
            {{ r.mine ? t('lobby.return') : t('spectate.watch') }}
          </a>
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

    <StopPanel>
      <form class="flex flex-col gap-2" @submit.prevent="practice">
        <h2 class="text-lg font-bold">
          {{ t('practice.title') }}
        </h2>
        <p class="text-sm text-amber-100/80">
          {{ t('practice.intro') }}
        </p>
        <div class="flex flex-wrap gap-3">
          <label class="flex flex-1 flex-col gap-1">{{ t('practice.bots') }}
            <select v-model.number="practiceBots" :class="INPUT"><option v-for="n in 4" :key="n" :value="n">{{ n }}</option></select>
          </label>
          <label class="flex flex-1 flex-col gap-1">{{ t('practice.level') }}
            <select v-model="practiceLevel" :class="INPUT">
              <option v-for="l in ['easy', 'normal', 'hard']" :key="l" :value="l">{{ t(`practice.${l}`) }}</option>
            </select>
          </label>
        </div>
        <button class="rounded-xl bg-amber-400 p-3 text-lg font-black text-[#1f1030] disabled:opacity-50" :disabled="busy">
          {{ t('practice.start') }}
        </button>
      </form>
    </StopPanel>

    <StopStatsPanel :ui-locale="uiLocale" />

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
        <template v-if="isStaff">
          <label for="stop-visibility">{{ t('lobby.visibility') }}</label>
          <select id="stop-visibility" v-model="visibility" :class="INPUT">
            <option value="public">
              {{ t('lobby.public') }}
            </option>
            <option value="private">
              {{ t('lobby.private') }}
            </option>
          </select>
        </template>
        <p v-else class="text-sm text-amber-100/80">
          {{ t('lobby.playerRoomNote', { max: playerRoomMaxPlayers }) }}
        </p>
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
        <details v-if="available.length > perRound" class="rounded-lg bg-white/5 p-2">
          <summary class="cursor-pointer font-bold">
            {{ t('lobby.categories', { chosen: chosen.length, total: available.length }) }}
          </summary>
          <div class="mt-2 grid grid-cols-2 gap-1 text-sm sm:grid-cols-3">
            <label v-for="c in available" :key="c.slug" class="flex items-center gap-2">
              <input v-model="chosen" type="checkbox" :value="c.slug">
              {{ categoryLabel(c) }}
            </label>
          </div>
          <p v-if="!selectionValid" role="alert" class="mt-2 text-sm text-red-200">
            {{ t('lobby.categoriesMin', { min: perRound }) }}
          </p>
        </details>
        <button class="rounded-xl bg-green-500 p-3 text-lg font-black text-[#0b2a14] disabled:opacity-50" :disabled="busy || !title.trim() || !selectionValid">
          {{ t('lobby.createAndEnter') }}
        </button>
      </form>
    </StopPanel>
  </StopPage>
</template>
