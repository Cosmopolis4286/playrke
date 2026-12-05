<script setup lang="ts">
/** Botón circular del tablero de juego (sonido, ajustes, power-ups). */
withDefaults(defineProps<{
  label: string
  active?: boolean
  disabled?: boolean
}>(), {
  active: false,
  disabled: false
})

defineEmits<{ click: [] }>()
</script>

<template>
  <button
    type="button"
    :aria-label="label"
    :title="label"
    :disabled="disabled"
    :aria-pressed="active"
    class="grid h-11 w-11 shrink-0 place-items-center rounded-full border-2 bg-[#0b1a52] text-[11px] font-black uppercase leading-none tracking-tight text-white transition duration-200 hover:scale-105 focus:outline-none focus-visible:ring-2 focus-visible:ring-cyan-300 disabled:cursor-not-allowed disabled:opacity-35 disabled:hover:scale-100 sm:h-12 sm:w-12"
    :class="active
      ? 'border-amber-400 shadow-[0_0_14px_rgba(251,191,36,0.55)]'
      : 'border-sky-500 shadow-[0_0_12px_rgba(14,165,233,0.45)]'"
    @click="$emit('click')"
  >
    <slot />
  </button>
</template>
