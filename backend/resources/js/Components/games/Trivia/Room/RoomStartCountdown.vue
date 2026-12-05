<script setup lang="ts">
import TriviaPanel from '../Arcade/TriviaPanel.vue'

/** Hora de inicio programada y tiempo que falta. */
defineProps<{
  startLabel: string
  countdown: string | null
}>()
</script>

<template>
  <TriviaPanel>
    <p class="text-xs text-slate-400">
      La partida empieza
    </p>
    <p class="text-base font-bold capitalize">
      {{ startLabel }}
    </p>
    <p v-if="countdown" class="mt-1 text-lg font-black tabular-nums text-cyan-300" aria-live="polite">
      {{ countdown }}
    </p>
  </TriviaPanel>
</template>
