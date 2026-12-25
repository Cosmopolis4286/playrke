<script setup lang="ts">
/**
 * Pregunta en curso dentro de una cápsula luminosa, con el tiempo restante a
 * ambos lados (sin tiempo, p. ej. en la revelación, los lados quedan vacíos).
 */
import { ref, watch } from 'vue'

const props = withDefaults(defineProps<{
  text: string
  timeLeft?: number | null
}>(), {
  timeLeft: null
})

/** El lector de pantalla no debe leer cada segundo: el tiempo restante se anuncia solo en estos instantes. */
const ANNOUNCE_AT = new Set([30, 20, 10, 5, 3, 2, 1])
const announcement = ref('')
watch(() => props.timeLeft, (seconds) => {
  if (seconds !== null && ANNOUNCE_AT.has(seconds)) announcement.value = `Quedan ${seconds} segundos`
})
</script>

<template>
  <section class="relative pt-3">
    <span
      class="absolute left-1/2 top-0 z-10 grid h-7 w-7 -translate-x-1/2 place-items-center rounded-full border-2 border-blue-500 bg-[#0b1a52] shadow-[0_0_10px_rgba(59,130,246,0.7)]"
      aria-hidden="true"
    >
      <svg viewBox="0 0 24 24" class="h-4 w-4 text-white" fill="currentColor"><path d="M20 12l-9-7v4H4v6h7v4z" /></svg>
    </span>

    <div class="flex min-h-[5.5rem] items-center gap-2 rounded-[2.5rem] border-2 border-blue-600 bg-[#03092a] px-3 py-3 shadow-[0_0_22px_rgba(37,99,235,0.45)] sm:px-5">
      <span
        class="w-10 shrink-0 text-center text-3xl font-black tabular-nums text-red-600 sm:w-14 sm:text-5xl"
        :class="timeLeft !== null && timeLeft <= 5 && 'animate-pulse motion-reduce:animate-none'"
        aria-hidden="true"
      >{{ timeLeft ?? '' }}</span>

      <h2 class="min-w-0 flex-1 text-center text-lg font-black leading-snug text-white sm:text-2xl" aria-live="polite">
        {{ text }}
      </h2>

      <span
        class="w-10 shrink-0 text-center text-3xl font-black tabular-nums text-red-600 sm:w-14 sm:text-5xl"
        :class="timeLeft !== null && timeLeft <= 5 && 'animate-pulse motion-reduce:animate-none'"
        aria-hidden="true"
      >{{ timeLeft ?? '' }}</span>
      <span class="sr-only" role="status" aria-live="polite">{{ announcement }}</span>
    </div>
  </section>
</template>
