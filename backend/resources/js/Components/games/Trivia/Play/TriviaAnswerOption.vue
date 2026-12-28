<script setup lang="ts">
import { computed } from 'vue'
import type { AnswerOptionState } from './answerPalette'

/** Opción de respuesta en forma de píldora: letra, texto y, al revelar, % de la sala. */
const props = withDefaults(defineProps<{
  letter: string
  text: string
  accent: string
  state?: AnswerOptionState
  disabled?: boolean
  /** Porcentaje de la sala que eligió esta opción (solo en la revelación). */
  share?: number | null
}>(), {
  state: 'idle',
  disabled: false,
  share: null
})

defineEmits<{ select: [] }>()

const RESULT_COLORS: Partial<Record<AnswerOptionState, string>> = {
  selected: '#67e8f9',
  correct: '#22c55e',
  wrong: '#ef4444'
}

const borderColor = computed(() => RESULT_COLORS[props.state] ?? props.accent)

const pillStyle = computed(() => ({
  borderColor: borderColor.value,
  boxShadow: props.state === 'dimmed' ? 'none' : `0 0 14px ${borderColor.value}66`
}))

/** El estado también se dice con palabras: el color y el icono no los percibe un lector de pantalla. */
const STATE_LABELS: Partial<Record<AnswerOptionState, string>> = {
  selected: 'tu respuesta',
  correct: 'respuesta correcta',
  wrong: 'tu respuesta, incorrecta'
}

const ariaLabel = computed(() => {
  const status = STATE_LABELS[props.state]
  const share = props.share !== null ? `, la eligió el ${props.share}% de la sala` : ''
  return `Opción ${props.letter}: ${props.text}${status ? `, ${status}` : ''}${share}`
})

const resultIcon = computed(() => (props.state === 'correct' ? '✓' : props.state === 'wrong' ? '✗' : null))
</script>

<template>
  <button
    type="button"
    :disabled="disabled"
    class="group block w-full appearance-none border-0 bg-transparent p-0 text-left transition-opacity duration-300 focus:outline-none disabled:cursor-default"
    :class="state === 'dimmed' ? 'opacity-50' : 'opacity-100'"
    :aria-label="ariaLabel"
    :aria-pressed="state === 'selected' || state === 'wrong' ? true : undefined"
    @click="$emit('select')"
  >
    <span
      class="flex items-center gap-3 rounded-full border-2 px-5 py-2.5 transition duration-200 group-focus-visible:ring-2 group-focus-visible:ring-white/70 sm:py-3"
      :class="[
        state === 'correct' ? 'bg-green-500/20'
        : state === 'wrong' ? 'bg-red-500/20'
          : state === 'selected' ? 'bg-cyan-400/15'
            : 'bg-[#050b33]',
        !disabled && 'group-hover:scale-[1.02] group-hover:bg-[#0a1450]',
      ]"
      :style="pillStyle"
    >
      <span class="w-7 shrink-0 text-center text-3xl font-black leading-none" :style="{ color: accent }">{{ letter }}</span>
      <span class="h-2 w-2 shrink-0 self-end rounded-full mb-1" :style="{ backgroundColor: accent }" aria-hidden="true" />
      <span class="min-w-0 flex-1 text-base font-extrabold tracking-wide text-slate-100 sm:text-xl">{{ text }}</span>
      <span v-if="share !== null" class="shrink-0 text-sm font-bold tabular-nums text-slate-300">{{ share }}%</span>
      <span
        v-if="resultIcon"
        class="shrink-0 text-xl font-black"
        :class="state === 'correct' ? 'text-green-400' : 'text-red-400'"
        aria-hidden="true"
      >{{ resultIcon }}</span>
    </span>

    <span v-if="share !== null" class="mx-6 mt-1 block h-1 overflow-hidden rounded-full bg-white/5" aria-hidden="true">
      <span
        class="block h-full rounded-full transition-[width] duration-700 motion-reduce:transition-none"
        :style="{ width: `${share}%`, backgroundColor: state === 'correct' ? '#22c55e' : accent }"
      />
    </span>
  </button>
</template>
