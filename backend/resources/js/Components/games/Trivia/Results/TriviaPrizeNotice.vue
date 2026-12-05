<script setup lang="ts">
import TriviaPanel from '../Arcade/TriviaPanel.vue'

/** Resultado del premio: ganado (con monto) o, si la sala lo tenía, no ganado. */
defineProps<{
  /** Monto ya formateado; ausente si no se ganó premio. */
  amount?: string | null
}>()
</script>

<template>
  <TriviaPanel v-if="amount" tone="success" class="text-center">
    <p class="mb-1 text-sm font-bold uppercase tracking-wider text-green-400">
      🎉 Premio ganado
    </p>
    <p class="text-3xl font-black text-green-300">
      {{ amount }}
    </p>
  </TriviaPanel>

  <TriviaPanel v-else class="text-center">
    <p class="text-sm text-slate-300">
      No ganaste premio esta vez
    </p>
    <p class="mt-1 text-xs text-slate-500">
      ¡Sigue practicando para la próxima!
    </p>
  </TriviaPanel>
</template>
