<script setup lang="ts">
import { computed } from 'vue'
import TriviaPanel from '../Arcade/TriviaPanel.vue'
import { rankMedal } from './resultsPresentation'

/** Medalla, titular y puesto del jugador al terminar la partida. */
const props = defineProps<{
  headline: string
  rank: number
  totalPlayers: number
}>()

const MEDAL_RINGS: Record<number, string> = {
  1: 'from-yellow-400 to-yellow-600 shadow-yellow-400/50',
  2: 'from-slate-300 to-slate-500 shadow-slate-300/40',
  3: 'from-amber-500 to-amber-700 shadow-amber-500/40'
}

const ring = computed(() => MEDAL_RINGS[props.rank] ?? 'from-blue-500 to-blue-700 shadow-blue-500/40')
</script>

<template>
  <TriviaPanel class="relative mt-10 text-center">
    <span
      class="absolute -top-10 left-1/2 grid h-20 w-20 -translate-x-1/2 place-items-center rounded-full bg-gradient-to-br text-4xl shadow-[0_0_30px] ring-4 ring-[#020a2b]"
      :class="ring"
      aria-hidden="true"
    >{{ rankMedal(rank) }}</span>

    <h2 class="mt-10 text-2xl font-black leading-tight">
      {{ headline }}
    </h2>

    <p class="mt-5 text-sm text-slate-400">
      Tu posición
    </p>
    <p class="mt-1 text-5xl font-black leading-none" :class="rank <= 3 ? 'text-yellow-400' : 'text-white'">
      #{{ rank }}
    </p>
    <p class="mt-2 text-xs text-slate-500">
      de {{ totalPlayers }} {{ totalPlayers === 1 ? 'jugador' : 'jugadores' }}
    </p>

    <div v-if="$slots.default" class="mt-5 space-y-4">
      <slot />
    </div>
  </TriviaPanel>
</template>
