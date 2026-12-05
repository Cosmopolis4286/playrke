<script setup lang="ts">
import TriviaPanel from '../Arcade/TriviaPanel.vue'
import { rankMedal } from './resultsPresentation'

export interface TriviaStandingEntry {
  position: number
  name: string
  score: number
  correctAnswers: number
  isCurrentPlayer: boolean
}

/** Clasificación final de la partida; resalta al jugador actual. */
defineProps<{
  entries: TriviaStandingEntry[]
}>()

const PODIUM_BACKGROUNDS: Record<number, string> = {
  1: 'linear-gradient(90deg, rgba(234,179,8,.22), transparent)',
  2: 'linear-gradient(90deg, rgba(156,163,175,.2), transparent)',
  3: 'linear-gradient(90deg, rgba(180,83,9,.22), transparent)'
}
</script>

<template>
  <TriviaPanel>
    <h3 class="mb-4 flex items-center justify-center gap-2 text-lg font-black">
      <span aria-hidden="true">🏆</span> Clasificación
    </h3>

    <ol class="space-y-2">
      <li
        v-for="entry in entries"
        :key="entry.position"
        class="flex items-center gap-3 rounded-xl border-[1px] p-3"
        :class="entry.isCurrentPlayer ? 'border-cyan-400/60 bg-cyan-500/10' : 'border-transparent bg-[#020a2b]/60'"
        :style="entry.isCurrentPlayer ? undefined : { background: PODIUM_BACKGROUNDS[entry.position] }"
      >
        <span class="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-[#06103d] text-sm font-bold text-slate-300">
          {{ entry.position <= 3 ? rankMedal(entry.position) : entry.position }}
        </span>

        <p class="min-w-0 flex-1 truncate text-sm font-semibold" :class="entry.isCurrentPlayer ? 'text-cyan-300' : 'text-white'">
          {{ entry.name }}
          <span v-if="entry.isCurrentPlayer" class="ml-1 text-xs text-cyan-400">(Tú)</span>
        </p>

        <div class="shrink-0 text-right">
          <p class="text-sm font-black tabular-nums">
            {{ entry.score }}
          </p>
          <p class="text-[10px] text-slate-500">
            {{ entry.correctAnswers }} {{ entry.correctAnswers === 1 ? 'acierto' : 'aciertos' }}
          </p>
        </div>
      </li>
    </ol>
  </TriviaPanel>
</template>
