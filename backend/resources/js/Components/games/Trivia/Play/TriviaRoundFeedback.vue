<script setup lang="ts">
/** Mensaje de estado de la ronda (respuesta registrada, resultado revelado…). */
withDefaults(defineProps<{
  title: string
  detail?: string | null
  tone?: 'info' | 'success' | 'danger' | 'warning'
}>(), {
  detail: null,
  tone: 'info'
})

const TONE_CLASSES = {
  info: 'text-cyan-300',
  success: 'text-green-400',
  danger: 'text-red-400',
  warning: 'text-amber-400'
} as const
</script>

<template>
  <div class="space-y-1 text-center" role="status" aria-live="polite">
    <p class="text-lg font-black" :class="TONE_CLASSES[tone]">
      {{ title }}
    </p>
    <p v-if="detail" class="text-xs text-slate-400 sm:text-sm">
      {{ detail }}
    </p>
  </div>
</template>
