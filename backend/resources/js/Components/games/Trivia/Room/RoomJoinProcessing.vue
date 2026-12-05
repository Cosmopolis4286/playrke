<script setup lang="ts">
import TriviaPanel from '../Arcade/TriviaPanel.vue'

/** Tarjeta de "procesando entrada" mientras se cobra la inscripción. */
defineProps<{
  title: string
  detail?: string | null
}>()
</script>

<template>
  <TriviaPanel class="text-center" role="status">
    <svg
      class="mx-auto h-8 w-8 animate-spin text-sky-400"
      fill="none"
      viewBox="0 0 24 24"
      aria-hidden="true"
    >
      <circle
        class="opacity-25"
        cx="12"
        cy="12"
        r="10"
        stroke="currentColor"
        stroke-width="4"
      />
      <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8z" />
    </svg>
    <h3 class="mt-3 text-base font-bold">
      {{ title }}
    </h3>
    <p v-if="detail" class="mt-1 text-xs text-slate-400">
      {{ detail }}
    </p>
  </TriviaPanel>
</template>
