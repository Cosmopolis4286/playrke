<script setup lang="ts">
/** Tarjeta del tema Stop. */
withDefaults(defineProps<{ tone?: 'default' | 'success' | 'warning' | 'danger' }>(), { tone: 'default' })

const TONES = {
  default: 'border-amber-300/40 bg-[#1b0b2e]',
  success: 'border-green-400/60 bg-green-500/10',
  warning: 'border-amber-400/60 bg-amber-500/10',
  danger: 'border-red-400/60 bg-red-500/10'
} as const
</script>

<template>
  <section class="rounded-2xl border-2 p-4" :class="TONES[tone]">
    <slot />
  </section>
</template>
