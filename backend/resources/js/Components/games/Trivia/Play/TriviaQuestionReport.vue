<script setup lang="ts">
import { ref } from 'vue'
import { triviaPlayApi, type QuestionReportReason } from '@js/composables/games/trivia/play/triviaPlayApi'

/** «Reportar pregunta»: el jugador avisa de una pregunta con la respuesta mal, confusa, vieja u ofensiva. */
const props = defineProps<{ gameId: string, questionId: string }>()

const REASONS: { value: QuestionReportReason, label: string }[] = [
  { value: 'wrong_answer', label: 'La respuesta correcta está mal' },
  { value: 'unclear', label: 'Pregunta confusa' },
  { value: 'outdated', label: 'Desactualizada' },
  { value: 'offensive', label: 'Ofensiva' }
]

type State = 'idle' | 'choosing' | 'sending' | 'done' | 'failed'
const state = ref<State>('idle')

async function send(reason: QuestionReportReason): Promise<void> {
  state.value = 'sending'
  try {
    const res = await triviaPlayApi.reportQuestion(props.gameId, props.questionId, reason)
    state.value = res.ok ? 'done' : 'failed'
  } catch {
    state.value = 'failed'
  }
}
</script>

<template>
  <div class="text-center text-xs text-slate-400">
    <p v-if="state === 'done'" role="status" aria-live="polite">
      Gracias, revisaremos la pregunta.
    </p>
    <button
      v-else-if="state === 'idle' || state === 'failed'"
      type="button"
      class="underline decoration-dotted hover:text-slate-200"
      @click="state = 'choosing'"
    >
      {{ state === 'failed' ? 'No se pudo enviar, reintentar' : 'Reportar pregunta' }}
    </button>
    <div
      v-else
      class="flex flex-wrap items-center justify-center gap-2"
      role="group"
      aria-label="Motivo del reporte"
    >
      <button
        v-for="reason in REASONS"
        :key="reason.value"
        type="button"
        :disabled="state === 'sending'"
        class="rounded-full border-[1px] border-slate-500/50 px-3 py-1 hover:border-slate-300 hover:text-slate-100 disabled:opacity-50"
        @click="send(reason.value)"
      >
        {{ reason.label }}
      </button>
    </div>
  </div>
</template>
