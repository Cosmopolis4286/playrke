<script setup lang="ts">
/** Dato del tablero: rótulo arriba y valor en una placa luminosa. */
withDefaults(defineProps<{
  label: string
  value: string | number
  /** money: montos (verde); info: el resto (cian). */
  tone?: 'money' | 'info'
}>(), {
  tone: 'info'
})
</script>

<template>
  <div class="min-w-0">
    <p class="mb-1 text-balance text-center text-[9px] font-black uppercase leading-tight tracking-wide text-slate-200 sm:text-[11px] sm:tracking-[0.18em]">
      {{ label }}
    </p>
    <p
      class="truncate rounded-[0.5rem] border-2 border-sky-400/90 bg-[#03081f] px-2 py-1 text-center text-sm font-black tabular-nums tracking-wide shadow-[inset_0_0_12px_rgba(14,165,233,0.25)] sm:text-lg sm:tracking-[0.15em]"
      :class="tone === 'money' ? 'text-emerald-400' : 'text-cyan-100'"
      :title="String(value)"
    >
      {{ value }}
    </p>
  </div>
</template>
