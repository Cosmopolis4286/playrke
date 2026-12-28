<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { Head } from '@inertiajs/vue3'
import { getRoute } from '@js/routes/triviaRoutes'
import { postJson } from '@js/composables/games/trivia/play/triviaPlayApi'
import { useTriviaDaily, type DailyQuestion } from '@js/composables/games/trivia/play/useTriviaDaily'
import Breadcrumb from '@js/Components/Common/Breadcrumb/Breadcrumb.vue'
import { crumbs } from '@js/Components/Common/Breadcrumb/breadcrumbs'
import TriviaArcadePage from '@js/Components/games/Trivia/Arcade/TriviaArcadePage.vue'
import TriviaActionLink from '@js/Components/games/Trivia/Arcade/TriviaActionLink.vue'
import TriviaPanel from '@js/Components/games/Trivia/Arcade/TriviaPanel.vue'
import TriviaSoloQuestion from '@js/Components/games/Trivia/Play/TriviaSoloQuestion.vue'
import TriviaStateCard from '@js/Components/games/Trivia/Play/TriviaStateCard.vue'

interface Standing { name: string, score: number, is_you: boolean }

interface PracticeState {
  available: boolean
  reason?: 'disabled'
  status?: 'none' | 'playing' | 'between' | 'finished'
  seconds?: number
  questions?: number
  runs_left_today?: number
  level?: 'easy' | 'medium' | 'hard'
  question?: DailyQuestion | null
  standings?: Standing[]
  summary?: { score: number, correct: number, time_ms: number } | null
}

const props = defineProps<{ practice: PracticeState }>()

const game = useTriviaDaily(props.practice, { begin: 'practiceBegin', answer: 'practiceAnswer' })
const { phase, question, result, selected, busy, failed, timeLeft } = game

// Al agotarse el tiempo se envía "sin responder": el servidor lo da por perdido igual, esto solo avanza la pantalla.
watch(timeLeft, (seconds) => { if (seconds === 0 && phase.value === 'playing') void game.answer(-1) })

const LEVELS = [
  { value: 'easy', label: 'Fácil', text: 'Bots que fallan bastante y piensan despacio.' },
  { value: 'medium', label: 'Medio', text: 'Rivales parejos: aciertan la mayoría.' },
  { value: 'hard', label: 'Difícil', text: 'Bots rápidos que casi no fallan.' }
] as const

/** En la pantalla final, «Jugar otra vez» vuelve a mostrar los niveles. */
const picking = ref(false)
const startError = ref<string | null>(null)
const showPicker = computed(() => phase.value === 'ready' || picking.value)

async function start(level: string): Promise<void> {
  startError.value = null
  const res = await postJson<{ success: boolean, message?: string }>(getRoute('practiceStart'), { level }).catch(() => null)
  if (!res?.ok) {
    startError.value = res?.data?.message ?? 'No se pudo empezar. Inténtalo de nuevo.'
    return
  }
  picking.value = false
  await game.begin()
}

const ms = (value: number) => `${(value / 1000).toFixed(1)} s`
const standings = computed(() => result.value?.standings ?? props.practice.standings ?? [])
const unavailableText = 'La práctica contra bots está desactivada por ahora.'
</script>

<template>
  <Head title="Práctica contra bots · Trivia" />

  <TriviaArcadePage>
    <Breadcrumb :items="crumbs('Trivia', 'Práctica contra bots')" />

    <TriviaStateCard
      v-if="phase === 'unavailable'"
      icon="🤖"
      title="Práctica no disponible"
      :text="unavailableText"
    />

    <!-- Elegir nivel -->
    <TriviaPanel v-else-if="showPicker">
      <div class="space-y-3">
        <div class="space-y-1 text-center">
          <p class="text-4xl" aria-hidden="true">
            🤖
          </p>
          <h1 class="text-2xl font-black">
            Práctica contra bots
          </h1>
          <p class="text-sm text-slate-300">
            {{ practice.questions }} preguntas contra tres rivales simulados. Sin costo, sin premios y sin afectar tus estadísticas.
          </p>
        </div>

        <div class="grid gap-3 sm:grid-cols-3" role="group" aria-label="Nivel de los bots">
          <button
            v-for="level in LEVELS"
            :key="level.value"
            type="button"
            :disabled="busy || practice.runs_left_today === 0"
            class="rounded-xl border-2 border-sky-500/40 bg-[#06103d] px-3 py-4 text-center transition hover:bg-[#0a1a5c] focus:outline-none focus-visible:ring-2 focus-visible:ring-cyan-300 disabled:opacity-50"
            @click="start(level.value)"
          >
            <span class="block text-lg font-black">{{ level.label }}</span>
            <span class="mt-1 block text-xs text-slate-400">{{ level.text }}</span>
          </button>
        </div>

        <p v-if="practice.runs_left_today === 0" class="text-center text-sm text-amber-300" role="status">
          Llegaste al límite de partidas de práctica de hoy. Vuelve mañana.
        </p>
        <p v-if="startError" class="text-center text-sm text-red-400" role="alert">
          {{ startError }}
        </p>
      </div>
    </TriviaPanel>

    <!-- Jugando o viendo el resultado de una pregunta -->
    <TriviaSoloQuestion
      v-else-if="(phase === 'playing' || phase === 'result') && question"
      :question="question"
      :phase="phase"
      :time-left="timeLeft"
      :result="result"
      :selected="selected"
      :busy="busy"
      :failed="failed"
      @answer="game.answer"
      @next="game.next"
    >
      <template #after-result>
        <ul v-if="result?.bots" class="space-y-1 text-center text-xs text-slate-300" aria-label="Qué hicieron los bots">
          <li v-for="bot in result.bots" :key="bot.name">
            {{ bot.name }}: {{ bot.is_correct ? `acertó +${bot.points}` : 'falló' }} · {{ ms(bot.time_ms) }}
          </li>
        </ul>
      </template>
    </TriviaSoloQuestion>

    <!-- Terminada -->
    <TriviaPanel v-else-if="phase === 'finished'">
      <div class="space-y-2 text-center">
        <p class="text-4xl" aria-hidden="true">
          🏁
        </p>
        <h1 class="text-2xl font-black">
          {{ standings[0]?.is_you ? '¡Ganaste a los bots!' : 'Partida terminada' }}
        </h1>
        <p v-if="practice.summary" class="text-lg font-bold text-sky-300">
          {{ practice.summary.score }} pts · {{ practice.summary.correct }}/{{ practice.questions }} aciertos · {{ ms(practice.summary.time_ms) }}
        </p>
        <button
          type="button"
          class="mt-2 w-full rounded-xl bg-gradient-to-r from-blue-600 to-sky-500 py-3 text-lg font-black hover:brightness-110 focus:outline-none focus-visible:ring-2 focus-visible:ring-cyan-300"
          @click="picking = true"
        >
          Jugar otra vez
        </button>
      </div>
    </TriviaPanel>

    <!-- Clasificación: en cada resultado y al terminar -->
    <section v-if="standings.length && (phase === 'result' || (phase === 'finished' && !picking))" aria-label="Clasificación" class="space-y-2">
      <h2 class="text-xs font-extrabold uppercase tracking-widest text-slate-300">
        Clasificación
      </h2>
      <ol class="space-y-1">
        <li
          v-for="(row, index) in standings"
          :key="row.name"
          class="flex items-center gap-3 rounded-lg border-[1px] px-3 py-2 text-sm"
          :class="row.is_you ? 'border-sky-400/60 bg-sky-500/10' : 'border-slate-500/30 bg-[#06103d]'"
        >
          <span class="w-6 text-center font-black text-sky-300">{{ index + 1 }}</span>
          <span class="min-w-0 flex-1 truncate font-semibold">{{ row.name }}</span>
          <span class="font-black tabular-nums">{{ row.score }}</span>
        </li>
      </ol>
    </section>

    <TriviaActionLink :href="getRoute('lobby')" variant="ghost">
      Volver al lobby
    </TriviaActionLink>
  </TriviaArcadePage>
</template>
