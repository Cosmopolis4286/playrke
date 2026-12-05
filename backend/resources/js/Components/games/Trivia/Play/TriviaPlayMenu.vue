<script setup lang="ts">
import { ref } from 'vue'
import { getRoute } from '@js/routes/triviaRoutes'
import TriviaRoundButton from './TriviaRoundButton.vue'

/** Menú de ajustes de la partida: pausa (solo anfitrión) y salida al lobby. */
const props = defineProps<{
  isHost: boolean
  isPaused: boolean
  canPause: boolean
  busy: boolean
}>()

const emit = defineEmits<{ togglePause: [] }>()

const open = ref(false)

function togglePause(): void {
  open.value = false
  emit('togglePause')
}
</script>

<template>
  <div class="relative">
    <TriviaRoundButton label="Ajustes" :active="open" @click="open = !open">
      <svg
        viewBox="0 0 24 24"
        class="h-6 w-6"
        fill="none"
        stroke="currentColor"
        stroke-width="2"
        aria-hidden="true"
      >
        <circle cx="12" cy="12" r="3" />
        <path d="M19.4 15a1.7 1.7 0 00.3 1.8l.1.1a2 2 0 11-2.8 2.8l-.1-.1a1.7 1.7 0 00-1.8-.3 1.7 1.7 0 00-1 1.5V21a2 2 0 11-4 0v-.1a1.7 1.7 0 00-1.1-1.5 1.7 1.7 0 00-1.8.3l-.1.1a2 2 0 11-2.8-2.8l.1-.1a1.7 1.7 0 00.3-1.8 1.7 1.7 0 00-1.5-1H3a2 2 0 110-4h.1a1.7 1.7 0 001.5-1.1 1.7 1.7 0 00-.3-1.8l-.1-.1a2 2 0 112.8-2.8l.1.1a1.7 1.7 0 001.8.3H9a1.7 1.7 0 001-1.5V3a2 2 0 114 0v.1a1.7 1.7 0 001 1.5 1.7 1.7 0 001.8-.3l.1-.1a2 2 0 112.8 2.8l-.1.1a1.7 1.7 0 00-.3 1.8V9a1.7 1.7 0 001.5 1H21a2 2 0 110 4h-.1a1.7 1.7 0 00-1.5 1z" />
      </svg>
    </TriviaRoundButton>

    <template v-if="open">
      <div class="fixed inset-0 z-20" aria-hidden="true" @click="open = false" />
      <div class="absolute left-0 top-full z-30 mt-2 w-48 overflow-hidden rounded-xl border-[1px] border-sky-500/50 bg-[#0b1a52] text-sm shadow-2xl" role="menu">
        <button
          v-if="props.isHost && (props.canPause || props.isPaused)"
          type="button"
          role="menuitem"
          class="block w-full px-4 py-3 text-left font-semibold text-amber-300 hover:bg-white/5 disabled:opacity-50"
          :disabled="props.busy"
          @click="togglePause"
        >
          {{ props.isPaused ? '▶️ Reanudar partida' : '⏸️ Pausar partida' }}
        </button>
        <a :href="getRoute('lobby')" role="menuitem" class="block px-4 py-3 font-semibold text-slate-200 hover:bg-white/5">
          🚪 Salir al lobby
        </a>
      </div>
    </template>
  </div>
</template>
