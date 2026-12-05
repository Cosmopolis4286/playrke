<script setup lang="ts">
import type { StatTone } from './resultsPresentation'

/** Cifra del resultado con su rótulo; el rótulo puede ocupar dos líneas sin desbordar. */
withDefaults(defineProps<{
  value: string | number
  label: string
  tone?: StatTone | 'info'
}>(), {
  tone: 'info'
})

const TONES = {
  good: 'text-green-400',
  warn: 'text-yellow-400',
  bad: 'text-red-400',
  info: 'text-cyan-300'
} as const
</script>

<template>
  <div class="flex min-w-0 flex-col items-center justify-center gap-1 rounded-xl border-[1px] border-sky-400/45 bg-[#020a2b]/70 px-0.5 py-3 text-center">
    <p class="text-2xl font-black tabular-nums" :class="TONES[tone]">
      {{ value }}
    </p>
    <p class="text-[9px] font-bold uppercase leading-tight tracking-normal text-slate-400">
      {{ label }}
    </p>
  </div>
</template>
