<script setup lang="ts">
/** Pantalla bloqueada mientras se procesa la unión a la sala. */
defineProps<{
  message: string
}>()
</script>

<template>
  <div class="fixed inset-0 z-40 flex items-center justify-center bg-black/50 backdrop-blur-sm" role="status" aria-live="polite">
    <div class="flex items-center gap-4 rounded-2xl border-2 border-sky-500/50 bg-[#03092a] px-8 py-6 shadow-xl">
      <svg
        class="h-6 w-6 animate-spin text-sky-400"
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
      <span class="text-sm font-medium text-slate-200">{{ message }}</span>
    </div>
  </div>
</template>
