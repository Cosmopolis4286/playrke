<script setup lang="ts">
import TriviaPanel from '../Arcade/TriviaPanel.vue'

/** Aviso destacado de la sala (cancelada, acceso denegado…). */
withDefaults(defineProps<{
  title: string
  tone?: 'warning' | 'danger'
}>(), {
  tone: 'warning'
})

const TITLE_COLORS = { warning: 'text-amber-300', danger: 'text-red-300' } as const
</script>

<template>
  <TriviaPanel :tone="tone" role="alert">
    <p class="text-sm font-bold" :class="TITLE_COLORS[tone]">
      {{ title }}
    </p>
    <div class="mt-0.5 text-xs text-slate-300">
      <slot />
    </div>
  </TriviaPanel>
</template>
