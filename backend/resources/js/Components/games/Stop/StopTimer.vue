<script setup lang="ts">
import { computed, ref, watch } from 'vue'

/** Segundos restantes con barra de progreso; se pone roja en los últimos 10 s. */
const props = defineProps<{ seconds: number; total: number; label: string }>()

const pct = computed(() => (props.total > 0 ? Math.min(100, Math.max(0, (props.seconds / props.total) * 100)) : 0))
const urgent = computed(() => props.seconds <= 10)
const critical = computed(() => props.seconds <= 5 && props.seconds > 0)

/** El lector de pantalla no debe leer cada segundo: solo se anuncia en estos instantes. */
const ANNOUNCE_AT = new Set([30, 20, 10, 5, 3, 2, 1])
const announcement = ref('')
watch(() => props.seconds, (s) => { if (ANNOUNCE_AT.has(s)) announcement.value = props.label })
</script>

<template>
  <div class="flex items-center gap-3" role="timer" :aria-label="label">
    <div class="h-3 flex-1 overflow-hidden rounded-full bg-white/10" aria-hidden="true">
      <div class="h-full rounded-full transition-all duration-300 motion-reduce:transition-none" :class="urgent ? 'bg-red-500' : 'bg-amber-400'" :style="{ width: pct + '%' }" />
    </div>
    <span class="w-12 text-right text-xl font-black tabular-nums" :class="[urgent ? 'text-red-400' : 'text-amber-300', critical && 'animate-pulse motion-reduce:animate-none']" aria-hidden="true">{{ seconds }}s</span>
    <span class="sr-only" role="status" aria-live="polite">{{ announcement }}</span>
  </div>
</template>
