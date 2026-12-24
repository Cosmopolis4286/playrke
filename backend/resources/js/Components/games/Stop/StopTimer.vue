<script setup lang="ts">
import { computed } from 'vue'

/** Segundos restantes con barra de progreso; se pone roja en los últimos 10 s. */
const props = defineProps<{ seconds: number; total: number }>()

const pct = computed(() => (props.total > 0 ? Math.min(100, Math.max(0, (props.seconds / props.total) * 100)) : 0))
const urgent = computed(() => props.seconds <= 10)
</script>

<template>
  <div class="flex items-center gap-3" role="timer" :aria-label="`${seconds} segundos restantes`">
    <div class="h-3 flex-1 overflow-hidden rounded-full bg-white/10" aria-hidden="true">
      <div class="h-full rounded-full transition-all duration-300" :class="urgent ? 'bg-red-500' : 'bg-amber-400'" :style="{ width: pct + '%' }" />
    </div>
    <span class="w-12 text-right text-xl font-black tabular-nums" :class="urgent ? 'text-red-400' : 'text-amber-300'" aria-hidden="true">{{ seconds }}s</span>
  </div>
</template>
