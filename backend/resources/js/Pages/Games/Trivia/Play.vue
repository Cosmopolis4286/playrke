<script setup lang="ts">
import { computed, onMounted, onUnmounted } from 'vue'
import { Head } from '@inertiajs/vue3'
import { getRoute } from '@js/routes/triviaRoutes'
import { useTriviaPlay } from '@js/composables/games/trivia/play/useTriviaPlay'
import { useTriviaBattle } from '@js/composables/games/trivia/play/useTriviaBattle'
import { useTriviaSounds } from '@js/composables/games/trivia/play/useTriviaSounds'
import TriviaArcadePage from '@js/Components/games/Trivia/Arcade/TriviaArcadePage.vue'
import TriviaStatsPanel, { type TriviaStat } from '@js/Components/games/Trivia/Play/TriviaStatsPanel.vue'
import TriviaRoundButton from '@js/Components/games/Trivia/Play/TriviaRoundButton.vue'
import TriviaPlayMenu from '@js/Components/games/Trivia/Play/TriviaPlayMenu.vue'
import TriviaQuestionBanner from '@js/Components/games/Trivia/Play/TriviaQuestionBanner.vue'
import TriviaAnswerOption from '@js/Components/games/Trivia/Play/TriviaAnswerOption.vue'
import TriviaRoundFeedback from '@js/Components/games/Trivia/Play/TriviaRoundFeedback.vue'
import TriviaRoundCounter from '@js/Components/games/Trivia/Play/TriviaRoundCounter.vue'
import TriviaBattleTray from '@js/Components/games/Trivia/Play/TriviaBattleTray.vue'
import TriviaQuestionReport from '@js/Components/games/Trivia/Play/TriviaQuestionReport.vue'
import TriviaStateCard from '@js/Components/games/Trivia/Play/TriviaStateCard.vue'
import { ANSWER_OPTIONS, type AnswerOptionState } from '@js/Components/games/Trivia/Play/answerPalette'
import type { TriviaPlayProps, PowerUpType } from '@js/types/trivia'

const props = defineProps<TriviaPlayProps>()

const sounds = useTriviaSounds()

const game = useTriviaPlay(props, {
  onCountdownSecond: () => sounds.play('tick'),
  onReveal: (outcome) => sounds.play(outcome === 'correct' ? 'correct' : 'wrong'),
  onQuestionLoaded: () => battle.onNewQuestion(),
  personalTimeLimitMs: (index) => battle.timeLimitFor(index)
})

// Trivia Battle (inactivo en salas clásicas: props.battle es null).
const battle = useTriviaBattle(
  props.battle,
  props.game.id,
  props.player.id,
  props.room.id,
  props.player.name,
  () => (game.question.value ? { id: game.question.value.id, index: game.questionIndex.value } : null)
)

const {
  status, question, questionIndex, totalQuestions, selectedAnswer, result, reveal, score,
  timeLeft, revealLeft, cancelledReason, isTogglingPause, hiddenOptions, doublePointsActive,
  usingPowerUp, correctIndex, outcome, isLastQuestion, canAnswer, connected, answerFailed, answeredProgress
} = game

// ── Teclado: 1-4 o A-D eligen la opción (si no se está escribiendo en un campo) ──
function onKeydown(event: KeyboardEvent): void {
  if (event.ctrlKey || event.metaKey || event.altKey || !canAnswer.value || !question.value) return
  const target = event.target as HTMLElement | null
  if (target && (target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName))) return
  const key = event.key.toLowerCase()
  const index = /^[1-4]$/.test(key) ? Number(key) - 1 : ['a', 'b', 'c', 'd'].indexOf(key)
  if (index < 0 || index >= question.value.options.length || isHidden(index)) return
  event.preventDefault()
  game.selectAnswer(index)
}
onMounted(() => document.addEventListener('keydown', onKeydown))
onUnmounted(() => document.removeEventListener('keydown', onKeydown))

// ── Tablero ───────────────────────────────────────────────────────────────────
const formatMoney = (amount: number) =>
  new Intl.NumberFormat('es-BO', { style: 'currency', currency: 'BOB', minimumFractionDigits: 2 }).format(amount)

const stats = computed<[TriviaStat, TriviaStat, TriviaStat, TriviaStat]>(() => [
  // Sala sin bote (gratuita): el primer dato es el puntaje propio.
  props.room.potAmount > 0
    ? { label: 'Bote a repartir', value: formatMoney(props.room.potAmount), tone: 'money' }
    : { label: 'Tu puntaje', value: `${score.value} pts`, tone: 'money' },
  { label: 'Sigue en juego', value: props.player.name },
  { label: 'Jugadores en juego', value: props.room.currentPlayers },
  { label: 'Cupos disponibles', value: Math.max(0, props.room.maxPlayers - props.room.currentPlayers) }
])

/** Power-ups que la sala habilita (los demás no se muestran). */
const extraPowerUps = computed(() =>
  ([
    { type: 'double_points', label: 'x2' },
    { type: 'extra_time', label: '+5s' }
  ] as const).filter(({ type }) => props.powerUps?.[type] !== undefined)
)

function powerUpDisabled(type: PowerUpType): boolean {
  return !canAnswer.value || usingPowerUp.value !== null || !game.hasPowerUp(type)
    || (type === 'double_points' && doublePointsActive.value)
}

// ── Opciones ──────────────────────────────────────────────────────────────────
/** Oculta por 50/50 o por la Pista de Battle (solo opciones incorrectas). */
function isHidden(index: number): boolean {
  return hiddenOptions.value.includes(index) || battle.hintFor(question.value?.id).includes(index)
}

function optionState(index: number): AnswerOptionState {
  if (correctIndex.value !== null) {
    if (index === correctIndex.value) return 'correct'
    if (index === selectedAnswer.value) return 'wrong'
    return 'dimmed'
  }
  if (selectedAnswer.value === index) return 'selected'
  return status.value === 'answered' ? 'dimmed' : 'idle'
}

/** Porcentaje de la sala que eligió cada opción; solo en la revelación. */
function optionShare(index: number): number | null {
  if (!reveal.value) return null
  if (reveal.value.answered_count === 0) return 0
  return Math.round(((reveal.value.distribution[index] ?? 0) / reveal.value.answered_count) * 100)
}

// ── Mensaje de la ronda ───────────────────────────────────────────────────────
const feedback = computed(() => {
  if (status.value === 'reveal' && reveal.value) {
    const letter = ANSWER_OPTIONS[reveal.value.correct_option_index]?.letter ?? '?'
    const next = isLastQuestion.value ? 'Resultados' : 'Siguiente pregunta'
    const detail = `Respuesta correcta: ${letter} · ${reveal.value.answered_count}/${reveal.value.player_count} respondieron · ${next} en ${revealLeft.value}s`

    if (outcome.value === 'correct') {
      const points = result.value ? ` +${result.value.points_earned} pts` : ''
      return { tone: 'success' as const, title: `¡Correcto!${points}`, detail }
    }
    if (outcome.value === 'wrong') return { tone: 'danger' as const, title: 'Incorrecto', detail }
    return { tone: 'warning' as const, title: 'Se acabó el tiempo', detail }
  }

  if (answerFailed.value && status.value === 'playing') {
    return { tone: 'danger' as const, title: 'No se pudo enviar tu respuesta', detail: 'Revisa tu conexión y vuelve a tocar una opción.' }
  }

  if (status.value === 'answered') {
    const title = selectedAnswer.value !== null ? 'Respuesta registrada'
      : timeLeft.value > 0 ? 'Pregunta saltada'
        : 'Se acabó el tiempo'
    const progress = answeredProgress.value
    // «N de M»: el servidor solo cuenta respuestas (no revela opciones). Es aproximado, así que nunca pasa de M.
    const count = progress && progress.players ? ` · ${Math.min(progress.answered, progress.players)} de ${progress.players} respondieron` : ''
    return { tone: 'info' as const, title, detail: `Esperando a los demás jugadores…${count}` }
  }

  return null
})

const showQuestion = computed(() => question.value !== null && ['playing', 'answered', 'reveal'].includes(status.value))
</script>

<template>
  <Head title="El Poder del Saber" />

  <TriviaArcadePage>
    <TriviaStatsPanel :stats="stats">
      <template #left>
        <TriviaRoundButton :label="sounds.enabled.value ? 'Silenciar sonido' : 'Activar sonido'" @click="sounds.toggle()">
          <svg
            viewBox="0 0 24 24"
            class="h-6 w-6"
            fill="none"
            stroke="currentColor"
            stroke-width="2"
            aria-hidden="true"
          >
            <path d="M11 5L6 9H3v6h3l5 4V5z" fill="currentColor" />
            <template v-if="sounds.enabled.value">
              <path d="M15.5 8.5a5 5 0 010 7" /><path d="M18.5 6a9 9 0 010 12" />
            </template>
            <path v-else d="M16 9l5 6M21 9l-5 6" />
          </svg>
        </TriviaRoundButton>
        <TriviaPlayMenu
          :is-host="isHost"
          :is-paused="status === 'paused'"
          :can-pause="!['cancelled', 'finished'].includes(status)"
          :busy="isTogglingPause"
          @toggle-pause="game.togglePause()"
        />
      </template>

      <template #right>
        <TriviaRoundButton label="50/50" :disabled="powerUpDisabled('fifty_fifty')" @click="game.usePowerUp('fifty_fifty')">
          50/50
        </TriviaRoundButton>
        <TriviaRoundButton label="Saltar pregunta" :disabled="powerUpDisabled('skip')" @click="game.usePowerUp('skip')">
          Salto
        </TriviaRoundButton>
      </template>
    </TriviaStatsPanel>

    <p v-if="!connected" role="status" class="rounded-lg border-2 border-amber-400 bg-amber-500/20 p-3 text-center text-sm font-semibold text-amber-100">
      Sin conexión en tiempo real: reconectando… Si respondes ahora, se reintentará el envío.
    </p>

    <TriviaStateCard
      v-if="status === 'paused'"
      tone="warning"
      icon="⏸️"
      title="Partida en pausa"
      text="La partida se reanudará en breve. Tu progreso está a salvo."
    >
      <button
        v-if="isHost"
        type="button"
        class="rounded-[0.5rem] bg-green-600 px-6 py-2 text-sm font-bold hover:bg-green-700 disabled:opacity-50"
        :disabled="isTogglingPause"
        @click="game.togglePause()"
      >
        ▶️ Reanudar partida
      </button>
    </TriviaStateCard>

    <TriviaStateCard
      v-else-if="status === 'cancelled'"
      tone="danger"
      icon="⚠️"
      title="La partida ha sido cancelada"
      :text="cancelledReason"
    >
      <a :href="getRoute('lobby')" class="inline-block rounded-[0.5rem] bg-blue-600 px-6 py-2 text-sm font-bold hover:bg-blue-700">
        Volver al lobby
      </a>
    </TriviaStateCard>

    <template v-else-if="showQuestion && question">
      <TriviaQuestionBanner
        :text="question.text"
        :time-left="status === 'reveal' ? null : timeLeft"
      />

      <TriviaBattleTray
        v-if="battle.enabled.value"
        :energy="battle.energy.value"
        :max-energy="battle.maxEnergy"
        :abilities="battle.abilities"
        :opponents="battle.opponents"
        :effect-labels="battle.effectLabels.value"
        :message="battle.message.value"
        :announcements="battle.announcements.value"
        :pending="battle.pending.value"
        :can-use="(a) => battle.canUse(a, ['playing', 'answered'].includes(status) && !isLastQuestion)"
        :cooldown-left="battle.cooldownLeft"
        @activate="(a, t) => battle.activate(a, t)"
      />

      <div v-if="extraPowerUps.length" class="flex justify-center gap-3">
        <TriviaRoundButton
          v-for="powerUp in extraPowerUps"
          :key="powerUp.type"
          :label="powerUp.label"
          :active="powerUp.type === 'double_points' && doublePointsActive"
          :disabled="powerUpDisabled(powerUp.type)"
          @click="game.usePowerUp(powerUp.type)"
        >
          {{ powerUp.label }}
        </TriviaRoundButton>
      </div>

      <div class="space-y-3 sm:space-y-4">
        <TriviaAnswerOption
          v-for="(text, index) in question.options"
          v-show="!isHidden(index)"
          :key="index"
          :letter="ANSWER_OPTIONS[index]?.letter ?? String(index + 1)"
          :accent="ANSWER_OPTIONS[index]?.accent ?? '#a855f7'"
          :text="text"
          :state="optionState(index)"
          :share="optionShare(index)"
          :disabled="!canAnswer"
          @select="game.selectAnswer(index)"
        />
      </div>

      <TriviaRoundFeedback v-if="feedback" v-bind="feedback" />

      <p
        v-if="status === 'reveal' && reveal?.explanation"
        role="status"
        class="mx-auto max-w-xl rounded-[0.5rem] border-[1px] border-cyan-400/30 bg-cyan-500/10 px-4 py-3 text-center text-sm text-slate-200"
      >
        <span class="font-bold text-cyan-300">¿Por qué? </span>{{ reveal.explanation }}
      </p>

      <TriviaQuestionReport
        v-if="['answered', 'reveal'].includes(status)"
        :key="question.id"
        :game-id="props.game.id"
        :question-id="question.id"
      />

      <img
        v-if="question.image"
        :src="question.image"
        alt="Imagen de la pregunta"
        class="mx-auto max-h-48 w-full max-w-sm rounded-[0.5rem] border-[1px] border-slate-500/40 object-cover"
      >
    </template>

    <TriviaStateCard v-else loading title="Esperando la siguiente pregunta…" />

    <TriviaRoundCounter v-if="totalQuestions > 0" :current="questionIndex" :total="totalQuestions" />
  </TriviaArcadePage>
</template>
