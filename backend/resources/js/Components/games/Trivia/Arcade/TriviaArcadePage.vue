<script setup lang="ts">
import TriviaBrandHeader from './TriviaBrandHeader.vue'

/**
 * Marco común de las pantallas de Trivia (lobby, sala de espera, juego y
 * resultados): fondo arcade, ancho de lectura y marca "El Poder del Saber".
 *
 * Siempre oscuro, como la pantalla de juego, sin depender del tema de la app:
 * redefine los tokens `--ds-*` para que cualquier componente hijo que los use
 * herede estos colores.
 */
withDefaults(defineProps<{
  /** Ancho máximo del contenido. */
  width?: 'narrow' | 'medium' | 'wide'
  /** Muestra el logotipo de El Poder del Saber arriba. */
  brand?: boolean
}>(), {
  width: 'narrow',
  brand: true
})

const WIDTHS = {
  narrow: 'max-w-2xl',
  medium: 'max-w-5xl',
  wide: 'max-w-6xl'
} as const
</script>

<template>
  <div class="trivia-arcade min-h-full px-3 py-4 text-white sm:px-6">
    <div class="mx-auto flex flex-col gap-5" :class="WIDTHS[width]">
      <TriviaBrandHeader v-if="brand" />
      <slot />
    </div>
  </div>
</template>

<style scoped>
.trivia-arcade {
  --ds-bg: #020a2b;
  --ds-surface: #06103d;
  --ds-surface-2: #0a1a5c;
  --ds-border: rgba(56, 189, 248, 0.22);
  --ds-border-2: rgba(56, 189, 248, 0.35);
  --ds-text: #e8efff;
  --ds-text-2: #a9bbd9;
  --ds-text-muted: #7f95bb;
  --ds-badge-bg: rgba(56, 189, 248, 0.12);
  --ds-badge-color: #bae6fd;
  --ds-overlay: rgba(2, 10, 43, 0.85);

  background-color: var(--ds-bg);
  background-image: radial-gradient(ellipse at top, rgba(37, 99, 235, 0.18), transparent 60%);
}
</style>

<style>
/*
 * Tailwind corre sin preflight (Bootstrap 4 convive en la app), así que faltan
 * los valores base de los bordes: sin `border-style: solid` un `border-2` no
 * dibuja nada. Se restablecen aquí con especificidad cero (:where), así que
 * cualquier utilidad `border-*` los supera.
 */
:where(.trivia-arcade) :where(*, ::before, ::after) {
  border-width: 0;
  border-style: solid;
  border-color: var(--ds-border);
}

/*
 * Bootstrap 4 (global) da margin-bottom a p, h1-h6, dl, dd, ol y ul. Se anula
 * con especificidad (0,0,2): gana a Bootstrap (0,0,1) y pierde ante cualquier
 * utilidad (0,1,0), de modo que `mb-*` sigue funcionando.
 */
:where(.trivia-arcade) :is(p, h1, h2, h3, h4, h5, h6, dl, dd, ol, ul):is(p, h1, h2, h3, h4, h5, h6, dl, dd, ol, ul) {
  margin-bottom: 0;
}
</style>
