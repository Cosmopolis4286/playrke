<script setup lang="ts">
import TriviaStatTile from './TriviaStatTile.vue'

export interface TriviaStat {
  label: string
  value: string | number
  tone?: 'money' | 'info'
}

/**
 * Tablero de la partida: cuatro datos en rejilla 2×2 flanqueados por dos
 * columnas de botones circulares (slots `left` y `right`).
 */
defineProps<{
  stats: [TriviaStat, TriviaStat, TriviaStat, TriviaStat]
}>()
</script>

<template>
  <section class="grid grid-cols-[auto_1fr_1fr_auto] items-end gap-x-2 gap-y-2 sm:gap-x-4" aria-label="Datos de la partida">
    <div class="row-span-2 flex h-full flex-col justify-around gap-2">
      <slot name="left" />
    </div>

    <TriviaStatTile v-for="stat in stats" :key="stat.label" v-bind="stat" />

    <div class="col-start-4 row-span-2 row-start-1 flex h-full flex-col justify-around gap-2">
      <slot name="right" />
    </div>
  </section>
</template>
