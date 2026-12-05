<script setup lang="ts">
import { categoryIcon } from './triviaLobby'

/** Búsqueda por texto y filtro por categoría. */
const props = defineProps<{
  search: string
  category: string
  categories: string[]
}>()

const emit = defineEmits<{
  'update:search': [value: string]
  'update:category': [value: string]
  /** El usuario terminó de escribir/eligió: aplicar filtros. */
  change: []
  clear: []
}>()

const hasFilters = () => props.search !== '' || props.category !== ''

function onInput(event: Event): void {
  emit('update:search', (event.target as HTMLInputElement).value)
  emit('change')
}

function toggleCategory(category: string): void {
  emit('update:category', props.category === category ? '' : category)
  emit('change')
}
</script>

<template>
  <div class="space-y-3">
    <div class="relative mx-auto max-w-md">
      <svg
        class="pointer-events-none absolute left-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400"
        fill="none"
        stroke="currentColor"
        viewBox="0 0 24 24"
        aria-hidden="true"
      >
        <path
          stroke-linecap="round"
          stroke-linejoin="round"
          stroke-width="2"
          d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"
        />
      </svg>
      <input
        :value="search"
        type="search"
        placeholder="Buscar sala…"
        aria-label="Buscar sala"
        class="w-full rounded-full border-2 border-sky-500/40 bg-[#03092a] py-2.5 pl-10 pr-4 text-sm text-white placeholder-slate-500 focus:border-sky-400 focus:outline-none focus:ring-2 focus:ring-sky-400/30"
        @input="onInput"
      >
    </div>

    <div v-if="categories.length" class="flex flex-wrap justify-center gap-2">
      <button
        v-for="item in categories"
        :key="item"
        type="button"
        :aria-pressed="category === item"
        class="inline-flex items-center gap-1 rounded-full border-2 px-3 py-1 text-xs font-bold transition focus:outline-none focus-visible:ring-2 focus-visible:ring-cyan-300"
        :class="category === item
          ? 'border-cyan-400 bg-cyan-400/20 text-cyan-100 shadow-[0_0_12px_rgba(34,211,238,0.4)]'
          : 'border-sky-500/30 bg-[#03092a] text-slate-300 hover:border-sky-400'"
        @click="toggleCategory(item)"
      >
        {{ categoryIcon(item) }} {{ item }}
      </button>
    </div>

    <p v-if="hasFilters()" class="text-center">
      <button type="button" class="text-xs text-slate-400 transition hover:text-cyan-300" @click="emit('clear')">
        ✕ Limpiar filtros
      </button>
    </p>
  </div>
</template>
