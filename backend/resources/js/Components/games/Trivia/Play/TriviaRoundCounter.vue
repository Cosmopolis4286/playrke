<script setup lang="ts">
/** Avance de la partida: "05/10". */
defineProps<{
  current: number
  total: number
}>()

const pad = (n: number) => String(n).padStart(2, '0')
</script>

<template>
  <p class="text-center text-3xl font-black tabular-nums tracking-wider text-slate-400" :aria-label="`Pregunta ${current} de ${total}`">
    {{ pad(current) }}/{{ pad(total) }}
  </p>
</template>
