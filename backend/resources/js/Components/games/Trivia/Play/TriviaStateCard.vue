<script setup lang="ts">
/** Pantalla de estado que reemplaza a la pregunta (esperando, pausa, cancelada). */
withDefaults(defineProps<{
  title: string
  text?: string | null
  tone?: 'info' | 'warning' | 'danger'
  /** Ícono decorativo; con `loading` se muestra un indicador giratorio. */
  icon?: string | null
  loading?: boolean
}>(), {
  text: null,
  tone: 'info',
  icon: null,
  loading: false
})

const TONE_CLASSES = {
  info: { ring: 'border-sky-500/60 bg-sky-500/10', title: 'text-sky-300' },
  warning: { ring: 'border-amber-500/60 bg-amber-500/10', title: 'text-amber-300' },
  danger: { ring: 'border-red-500/60 bg-red-500/10', title: 'text-red-300' }
} as const
</script>

<template>
  <div class="space-y-4 py-12 text-center" role="status">
    <div class="mx-auto grid h-16 w-16 place-items-center rounded-full border-2" :class="TONE_CLASSES[tone].ring" aria-hidden="true">
      <svg
        v-if="loading"
        class="h-8 w-8 animate-spin motion-reduce:animate-none text-sky-400"
        fill="none"
        viewBox="0 0 24 24"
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
      <span v-else class="text-3xl">{{ icon }}</span>
    </div>
    <p class="text-lg font-black" :class="TONE_CLASSES[tone].title">
      {{ title }}
    </p>
    <p v-if="text" class="mx-auto max-w-sm text-sm text-slate-400">
      {{ text }}
    </p>
    <div v-if="$slots.default" class="pt-2">
      <slot />
    </div>
  </div>
</template>
