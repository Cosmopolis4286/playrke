<script setup lang="ts">
import { computed } from 'vue'
import { ANSWER_OPTIONS } from '../Play/answerPalette'
import {
  feeLabel, fillPercent, fillTone, GAME_MODES, hasFee, hasPrize, prizeLabel, type FillTone, type LobbyRoom
} from './triviaLobby'

/** Sala del lobby: premio, estado, ocupación y condiciones de entrada. */
const props = defineProps<{
  room: LobbyRoom
  /** Posición en la lista; varía el color de acento de la tarjeta. */
  index: number
}>()

defineEmits<{ open: [] }>()

const FILL_COLORS: Record<FillTone, string> = {
  low: 'from-emerald-400 to-teal-400',
  medium: 'from-amber-400 to-orange-400',
  high: 'from-red-400 to-rose-500'
}

const accent = computed(() => ANSWER_OPTIONS[props.index % ANSWER_OPTIONS.length].accent)
const percent = computed(() => fillPercent(props.room))
const isWaiting = computed(() => props.room.status === 'waiting')
const mode = computed(() => GAME_MODES[props.room.game_mode])
</script>

<template>
  <button
    type="button"
    class="group block w-full overflow-hidden rounded-2xl border-2 bg-[#03092a] text-left transition duration-200 hover:-translate-y-1 focus:outline-none focus-visible:ring-2 focus-visible:ring-cyan-300"
    :style="{ borderColor: `${accent}66`, boxShadow: `0 0 16px ${accent}22` }"
    @click="$emit('open')"
  >
    <div class="h-1 w-full" :style="{ backgroundColor: accent }" />

    <div class="space-y-3 p-4">
      <div
        v-if="hasPrize(room)"
        class="flex items-center justify-between rounded-[0.5rem] border-[1px] border-amber-400/40 bg-amber-400/10 px-3 py-2"
      >
        <div class="flex items-center gap-2">
          <span class="text-lg" aria-hidden="true">🏆</span>
          <div class="leading-tight">
            <p class="text-[10px] font-bold uppercase tracking-wide text-amber-300">
              {{ room.prize_type === 'accumulated' ? 'Bote' : 'Premio' }}
            </p>
            <p class="text-base font-black tabular-nums text-amber-200">
              {{ prizeLabel(room) }}
            </p>
          </div>
        </div>
      </div>

      <div class="flex items-start justify-between gap-2">
        <div class="min-w-0">
          <p class="truncate text-sm font-bold leading-tight text-white">
            {{ room.title }}
          </p>
          <code class="font-mono text-[10px] text-slate-500">{{ room.code }}</code>
          <span v-if="room.visibility === 'private'" class="ml-1.5 rounded bg-violet-400/15 px-1.5 py-0.5 text-[10px] font-bold text-violet-200">🔒 Privada</span>
        </div>
        <span
          class="inline-flex shrink-0 items-center gap-1 rounded-full border-[1px] px-2 py-0.5 text-[10px] font-bold"
          :class="isWaiting ? 'border-emerald-400/40 bg-emerald-400/10 text-emerald-300' : 'border-sky-400/40 bg-sky-400/10 text-sky-300'"
        >
          <span class="h-1.5 w-1.5 animate-pulse rounded-full" :class="isWaiting ? 'bg-emerald-400' : 'bg-sky-400'" />
          {{ isWaiting ? 'En espera' : 'En juego' }}
        </span>
      </div>

      <div class="space-y-1.5 rounded-[0.5rem] border-[1px] border-sky-400/40 bg-[#020a2b]/70 p-2.5">
        <div class="flex items-center justify-between text-[11px] text-slate-400">
          <span>Inscritos</span>
          <span class="text-xs font-black tabular-nums text-white">
            {{ room.current_players }}<span class="font-normal text-slate-500">/{{ room.max_players }}</span>
          </span>
        </div>
        <div class="h-1.5 w-full overflow-hidden rounded-full bg-white/10">
          <div
            class="h-full rounded-full bg-gradient-to-r transition-[width] duration-700"
            :class="FILL_COLORS[fillTone(percent)]"
            :style="{ width: `${percent}%` }"
          />
        </div>
      </div>

      <div class="flex flex-wrap gap-1 text-[11px] font-medium">
        <span class="rounded-full bg-white/10 px-2 py-0.5 text-slate-200">{{ mode.icon }} {{ mode.label }}</span>
        <span class="rounded-full bg-indigo-400/15 px-2 py-0.5 text-indigo-200">❓ {{ room.question_count }}</span>
        <span class="rounded-full bg-cyan-400/15 px-2 py-0.5 text-cyan-200">⏱ {{ room.time_per_question }}s</span>
        <span
          class="ml-auto rounded-full px-2 py-0.5 font-bold"
          :class="hasFee(room) ? 'bg-violet-400/20 text-violet-200' : 'bg-emerald-400/15 text-emerald-300'"
        >
          {{ hasFee(room) ? `💳 ${feeLabel(room)}` : '✅ Gratis' }}
        </span>
      </div>

      <p
        class="w-full rounded-xl py-2.5 text-center text-xs font-black text-white transition group-hover:brightness-110"
        :style="{ background: isWaiting ? `linear-gradient(90deg, ${accent}, #0ea5e9)` : '#475569' }"
      >
        {{ isWaiting ? 'Unirse ahora 🚀' : 'Ver sala 👁' }}
      </p>
    </div>
  </button>
</template>
