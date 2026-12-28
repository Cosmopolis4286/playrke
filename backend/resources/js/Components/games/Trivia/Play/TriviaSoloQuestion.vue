<script setup lang="ts">
import { computed } from 'vue'
import type { DailyQuestion, DailyResult } from '@js/composables/games/trivia/play/useTriviaDaily'
import TriviaQuestionBanner from './TriviaQuestionBanner.vue'
import TriviaAnswerOption from './TriviaAnswerOption.vue'
import TriviaRoundFeedback from './TriviaRoundFeedback.vue'
import { ANSWER_OPTIONS, type AnswerOptionState } from './answerPalette'

/** Pregunta de un modo en solitario (reto diario, práctica): tiempo, opciones, resultado y explicación. */
const props = defineProps<{
  question: DailyQuestion
  phase: 'playing' | 'result'
  timeLeft: number | null
  result: DailyResult | null
  selected: number | null
  busy: boolean
  failed: boolean
}>()

defineEmits<{ answer: [index: number], next: [] }>()

function optionState(index: number): AnswerOptionState {
  if (props.phase === 'playing') return props.selected === index ? 'selected' : 'idle'
  if (!props.result) return 'idle'
  if (index === props.result.correct_option_index) return 'correct'
  if (index === props.selected) return 'wrong'
  return 'dimmed'
}

const feedback = computed(() => {
  const r = props.result
  if (!r) return null
  if (r.timed_out) return { tone: 'warning' as const, title: 'Se acabó el tiempo', detail: null }
  return r.is_correct
    ? { tone: 'success' as const, title: `¡Correcto! +${r.points} pts`, detail: null }
    : { tone: 'danger' as const, title: 'Incorrecto', detail: null }
})
</script>

<template>
  <p class="text-center text-xs font-bold uppercase tracking-widest text-slate-400">
    Pregunta {{ question.index }} de {{ question.total }}
  </p>
  <TriviaQuestionBanner :text="question.text" :time-left="phase === 'playing' ? timeLeft : null" />

  <div class="space-y-3 sm:space-y-4">
    <TriviaAnswerOption
      v-for="(text, index) in question.options"
      :key="index"
      :letter="ANSWER_OPTIONS[index]?.letter ?? String(index + 1)"
      :accent="ANSWER_OPTIONS[index]?.accent ?? '#a855f7'"
      :text="text"
      :state="optionState(index)"
      :disabled="phase !== 'playing' || busy"
      @select="$emit('answer', index)"
    />
  </div>

  <p v-if="failed" class="text-center text-sm text-red-400" role="alert">
    No se pudo enviar tu respuesta. Toca una opción otra vez.
  </p>

  <template v-if="phase === 'result' && result">
    <TriviaRoundFeedback v-if="feedback" v-bind="feedback" />
    <p v-if="result.explanation" role="status" class="mx-auto max-w-xl rounded-[0.5rem] border-[1px] border-cyan-400/30 bg-cyan-500/10 px-4 py-3 text-center text-sm text-slate-200">
      <span class="font-bold text-cyan-300">¿Por qué? </span>{{ result.explanation }}
    </p>
    <slot name="after-result" />
    <button
      type="button"
      :disabled="busy"
      class="w-full rounded-xl bg-gradient-to-r from-blue-600 to-sky-500 py-3 text-lg font-black hover:brightness-110 focus:outline-none focus-visible:ring-2 focus-visible:ring-cyan-300 disabled:opacity-50"
      @click="$emit('next')"
    >
      {{ result.finished ? 'Ver resultado' : 'Siguiente pregunta' }}
    </button>
  </template>
</template>
