<script setup lang="ts">
import { useTriviaLobbyRefresh } from '@js/composables/games/trivia/room/useTriviaLobbyRefresh'
import { ref, computed } from 'vue'
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import debounce from 'lodash/debounce'
import { getRoute } from '@js/routes/triviaRoutes'
import TriviaArcadePage from '@js/Components/games/Trivia/Arcade/TriviaArcadePage.vue'
import TriviaStateCard from '@js/Components/games/Trivia/Play/TriviaStateCard.vue'
import TriviaLobbyStats from '@js/Components/games/Trivia/Lobby/TriviaLobbyStats.vue'
import TriviaLobbyFilters from '@js/Components/games/Trivia/Lobby/TriviaLobbyFilters.vue'
import TriviaJoinByCode from '@js/Components/games/Trivia/Lobby/TriviaJoinByCode.vue'
import TriviaRoomCard from '@js/Components/games/Trivia/Lobby/TriviaRoomCard.vue'
import { categoryIcon, groupByCategory, UNCATEGORIZED, type LobbyRoom } from '@js/Components/games/Trivia/Lobby/triviaLobby'

const props = defineProps<{
  rooms: LobbyRoom[]
  categories: string[]
  stats: { waiting: number; playing: number; total: number }
  filters: { search: string; category: string }
  pvpEnabled?: boolean
}>()

const showPvp = computed(() => props.pvpEnabled === true)

// Error de "Tengo un código" (código inválido o usuario bloqueado).
const page = usePage()
const codeError = computed(() => (page.props.errors as Record<string, string> | undefined)?.code ?? null)

const search = ref(props.filters.search ?? '')
const category = ref(props.filters.category ?? '')

function applyFilters(): void {
  // Solo cambian las salas, los conteos y los filtros: el resto de la página no se vuelve a pedir.
  router.get(getRoute('lobby'), { search: search.value, category: category.value }, { preserveState: true, replace: true, only: ['rooms', 'stats', 'filters', 'categories'] })
}

const applyFiltersDebounced = debounce(applyFilters, 300)

// La lista se mantiene al día sola (solo salas y conteos, con la pestaña visible).
useTriviaLobbyRefresh()

function clearFilters(): void {
  search.value = ''
  category.value = ''
  applyFilters()
}

const hasFilters = computed(() => search.value !== '' || category.value !== '')
const groups = computed(() => groupByCategory(props.rooms))

const openRoom = (room: LobbyRoom) => router.get(getRoute('roomLobby', { code: room.code }))
</script>

<template>
  <Head title="Lobby · Trivia" />

  <TriviaArcadePage width="wide">
    <TriviaLobbyStats :total="stats.total" :waiting="stats.waiting" :playing="stats.playing" />

    <Link
      :href="getRoute('daily')"
      class="flex items-center gap-3 rounded-xl border-2 border-amber-400/40 bg-amber-400/10 px-4 py-3 transition hover:bg-amber-400/20 focus:outline-none focus-visible:ring-2 focus-visible:ring-amber-300"
    >
      <span class="text-2xl" aria-hidden="true">📅</span>
      <span class="min-w-0 flex-1">
        <span class="block font-black text-amber-200">Reto diario</span>
        <span class="block text-xs text-slate-300">Las mismas preguntas para todos, gratis. Un intento al día.</span>
      </span>
      <span aria-hidden="true">→</span>
    </Link>

    <Link
      :href="getRoute('practice')"
      class="flex items-center gap-3 rounded-xl border-2 border-sky-400/40 bg-sky-400/10 px-4 py-3 transition hover:bg-sky-400/20 focus:outline-none focus-visible:ring-2 focus-visible:ring-sky-300"
    >
      <span class="text-2xl" aria-hidden="true">🤖</span>
      <span class="min-w-0 flex-1">
        <span class="block font-black text-sky-200">Práctica contra bots</span>
        <span class="block text-xs text-slate-300">Entrena en solitario, sin costo ni estadísticas.</span>
      </span>
      <span aria-hidden="true">→</span>
    </Link>

    <Link
      v-if="showPvp"
      :href="getRoute('pvp')"
      class="flex items-center gap-3 rounded-xl border-2 border-emerald-400/40 bg-emerald-400/10 px-4 py-3 transition hover:bg-emerald-400/20 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-300"
    >
      <span class="text-2xl" aria-hidden="true">⚔️</span>
      <span class="min-w-0 flex-1">
        <span class="block font-black text-emerald-200">Partida rápida PvP</span>
        <span class="block text-xs text-slate-300">Elige cuántos rivales y cuánto entras: más rivales, más premio.</span>
      </span>
      <span aria-hidden="true">→</span>
    </Link>

    <TriviaJoinByCode :error="codeError" />

    <TriviaLobbyFilters
      v-model:search="search"
      v-model:category="category"
      :categories="categories"
      @change="applyFiltersDebounced"
      @clear="clearFilters"
    />

    <TriviaStateCard
      v-if="rooms.length === 0"
      icon="🎮"
      title="No hay salas disponibles"
      text="Vuelve pronto: las salas aparecen en tiempo real."
    />

    <!-- Con filtros, una sola lista; sin filtros, agrupada por categoría. -->
    <div v-else-if="hasFilters" class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
      <TriviaRoomCard
        v-for="(room, index) in rooms"
        :key="room.id"
        :room="room"
        :index="index"
        @open="openRoom(room)"
      />
    </div>

    <section
      v-for="group in groups"
      v-else
      :key="group.name"
      class="space-y-3"
    >
      <div class="flex items-center gap-2.5">
        <span class="text-xl" aria-hidden="true">{{ categoryIcon(group.name === UNCATEGORIZED ? null : group.name) }}</span>
        <h2 class="text-xs font-extrabold uppercase tracking-widest text-slate-300">
          {{ group.name }}
        </h2>
        <span class="rounded-full bg-sky-400/15 px-2 py-0.5 text-[11px] font-bold text-sky-300">{{ group.rooms.length }}</span>
        <div class="h-px flex-1 bg-gradient-to-r from-sky-500/40 to-transparent" />
      </div>

      <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
        <TriviaRoomCard
          v-for="(room, index) in group.rooms"
          :key="room.id"
          :room="room"
          :index="index"
          @open="openRoom(room)"
        />
      </div>
    </section>
  </TriviaArcadePage>
</template>
