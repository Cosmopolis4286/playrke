<script setup lang="ts">
/**
 * Marco común de las pantallas de Stop: fondo oscuro, ancho de lectura y marca.
 * Redefine los tokens y repone los valores base de Tailwind (sin preflight, por
 * convivir con Bootstrap 4): sin `border-style: solid` un borde no se dibuja.
 */
withDefaults(defineProps<{ width?: 'narrow' | 'medium', homeLabel?: string }>(), { width: 'narrow', homeLabel: 'Stop' })

const WIDTHS = { narrow: 'max-w-xl', medium: 'max-w-3xl' } as const
</script>

<template>
  <div class="stop-arcade min-h-full px-3 py-4 text-white sm:px-6">
    <div class="mx-auto flex flex-col gap-4" :class="WIDTHS[width]">
      <header class="flex items-center justify-between">
        <a href="/stop" class="text-2xl font-black tracking-widest text-amber-300" :aria-label="homeLabel">STOP<span class="text-red-400">!</span></a>
        <slot name="aside" />
      </header>
      <slot />
    </div>
  </div>
</template>

<style scoped>
.stop-arcade {
  background-color: #12071f;
  background-image: radial-gradient(ellipse at top, rgba(190, 24, 93, 0.22), transparent 60%);
}
</style>

<style>
:where(.stop-arcade) :where(*, ::before, ::after) {
  border-width: 0;
  border-style: solid;
  border-color: rgba(251, 191, 36, 0.35);
}

/* Bootstrap 4 da margin-bottom a p/h*/ul/ol: se anula con especificidad (0,0,2). */
:where(.stop-arcade) :is(p, h1, h2, h3, h4, h5, h6, dl, dd, ol, ul):is(p, h1, h2, h3, h4, h5, h6, dl, dd, ol, ul) {
  margin-bottom: 0;
}

.stop-arcade input,
.stop-arcade select {
  color: #1f1030;
}

.stop-arcade :focus-visible {
  outline: 3px solid #fbbf24;
  outline-offset: 2px;
}
</style>
