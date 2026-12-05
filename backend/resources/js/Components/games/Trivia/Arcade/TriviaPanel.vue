<script setup lang="ts">
/** Tarjeta del tema arcade: borde luminoso y fondo oscuro. */
withDefaults(defineProps<{
  /** Realce del borde según el significado (premio, error…). */
  tone?: 'default' | 'success' | 'warning' | 'danger'
  padded?: boolean
}>(), {
  tone: 'default',
  padded: true
})

const TONES = {
  default: 'border-sky-500/40 shadow-[0_0_18px_rgba(14,165,233,0.12)]',
  success: 'border-green-500/50 bg-green-500/10',
  warning: 'border-amber-500/50 bg-amber-500/10',
  danger: 'border-red-500/50 bg-red-500/10'
} as const
</script>

<template>
  <section
    class="rounded-2xl border-2 bg-[#03092a]"
    :class="[TONES[tone], padded && 'p-4 sm:p-5']"
  >
    <slot />
  </section>
</template>
