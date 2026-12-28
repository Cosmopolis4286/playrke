<script setup lang="ts">
import Breadcrumb from '@js/Components/Common/Breadcrumb/Breadcrumb.vue'
import { crumbs } from '@js/Components/Common/Breadcrumb/breadcrumbs'
/** Ranking de habilidad (Elo) de Trivia: solo username, puesto propio resaltado. */
import { Head, router } from '@inertiajs/vue3'
import { getRoute } from '@js/routes/triviaRoutes'

interface RatedPlayer {
  rank: number
  name: string
  rating: number
  peak_rating: number
  tier: string
  tier_label: string
  tier_color: string
  games_played: number
  podiums: number
  win_rate: number
  is_me: boolean
}

interface MyStanding {
  rating: number
  tier: string
  tier_label: string
  games_played: number
  rank: number | null
}

withDefaults(defineProps<{
  players: RatedPlayer[]
  tier: string | null
  me: MyStanding | null
  minGames: number
}>(), { players: () => [], tier: null, me: null, minGames: 5 })

const tiers = [
  { key: '', label: 'Todos' },
  { key: 'diamond', label: 'Diamante' },
  { key: 'platinum', label: 'Platino' },
  { key: 'gold', label: 'Oro' },
  { key: 'silver', label: 'Plata' },
  { key: 'bronze', label: 'Bronce' }
]

function changeTier(key: string): void {
  router.get(getRoute('skillRanking'), key ? { tier: key } : {}, { preserveState: true, replace: true })
}
</script>

<template>
  <Head title="Ranking de habilidad - Trivia" />

  <div class="py-6">
    <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
      <Breadcrumb class="mb-2" :items="crumbs('Trivia', 'Ranking de habilidad')" />
      <div>
        <h1 class="text-2xl font-bold">
          Ranking de habilidad
        </h1>
        <p class="text-sm opacity-70 mt-1">
          Puntuación Elo por rendimiento. Aparecen quienes tienen al menos {{ minGames }} partidas.
        </p>
      </div>

      <div v-if="me" class="rounded-lg border p-4">
        <p class="font-semibold">
          Tu puntuación: {{ me.rating }} · {{ me.tier_label }} · {{ me.games_played }} partidas
        </p>
        <p class="text-sm opacity-70">
          <template v-if="me.rank">
            Puesto #{{ me.rank }}
          </template>
          <template v-else>
            Juega {{ Math.max(0, minGames - me.games_played) }} partida(s) más para entrar al ranking.
          </template>
        </p>
      </div>

      <div class="flex flex-wrap gap-2">
        <button
          v-for="t in tiers"
          :key="t.key"
          type="button"
          class="px-3 py-1 rounded-md text-sm border"
          :class="(tier ?? '') === t.key ? 'font-bold' : 'opacity-70'"
          @click="changeTier(t.key)"
        >
          {{ t.label }}
        </button>
      </div>

      <p v-if="players.length === 0" class="opacity-70">
        Todavía no hay jugadores clasificados.
      </p>
      <table v-else class="w-full text-sm">
        <thead>
          <tr class="text-left">
            <th>#</th><th>Jugador</th><th>Tier</th><th class="text-right">
              Rating
            </th><th class="text-right">
              Partidas
            </th><th class="text-right">
              Podios
            </th><th class="text-right">
              % podio
            </th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="p in players" :key="p.rank" :class="p.is_me ? 'font-bold' : ''">
            <td>{{ p.rank }}</td>
            <td>{{ p.name }}<span v-if="p.is_me" class="ml-1 text-xs">(tú)</span></td>
            <td :style="{ color: p.tier_color }">
              {{ p.tier_label }}
            </td>
            <td class="text-right">
              {{ p.rating }}
            </td>
            <td class="text-right">
              {{ p.games_played }}
            </td>
            <td class="text-right">
              {{ p.podiums }}
            </td>
            <td class="text-right">
              {{ Math.round(p.win_rate * 100) }}%
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>
