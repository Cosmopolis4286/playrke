<script setup lang="ts">
import { computed, watch } from 'vue'
import { Head } from '@inertiajs/vue3'
import { getRoute } from '@js/routes/triviaRoutes'
import { useTriviaDaily, type DailyState } from '@js/composables/games/trivia/play/useTriviaDaily'
import Breadcrumb from '@js/Components/Common/Breadcrumb/Breadcrumb.vue'
import { crumbs } from '@js/Components/Common/Breadcrumb/breadcrumbs'
import TriviaArcadePage from '@js/Components/games/Trivia/Arcade/TriviaArcadePage.vue'
import TriviaActionLink from '@js/Components/games/Trivia/Arcade/TriviaActionLink.vue'
import TriviaPanel from '@js/Components/games/Trivia/Arcade/TriviaPanel.vue'
import TriviaSoloQuestion from '@js/Components/games/Trivia/Play/TriviaSoloQuestion.vue'
import TriviaStateCard from '@js/Components/games/Trivia/Play/TriviaStateCard.vue'

const props = defineProps<{ daily: DailyState }>()

const game = useTriviaDaily(props.daily)
const { phase, question, result, selected, busy, failed, timeLeft } = game

// Al agotarse el tiempo se envía "sin responder": el servidor lo da por perdido igual, esto solo avanza la pantalla.
watch(timeLeft, (seconds) => { if (seconds === 0 && phase.value === 'playing') void game.answer(-1) })

const seconds = (ms: number) => `${(ms / 1000).toFixed(1)} s`
const streak = computed(() => props.daily.streak ?? 0)
const ranking = computed(() => props.daily.ranking ?? [])
const unavailableText = computed(() => props.daily.reason === 'disabled'
  ? 'El reto diario está desactivado por ahora.'
  : 'Aún no hay suficientes preguntas para armar el reto de hoy. Vuelve más tarde.')
</script>

<template>
  <Head title="Reto diario · Trivia" />

  <TriviaArcadePage>
    <Breadcrumb :items="crumbs('Trivia', 'Reto diario')" />

    <TriviaStateCard
      v-if="phase === 'unavailable'"
      icon="📅"
      title="Reto diario no disponible"
      :text="unavailableText"
    />

    <!-- Antes de empezar -->
    <template v-else-if="phase === 'ready'">
      <TriviaPanel>
        <div class="space-y-3 text-center">
          <p class="text-4xl" aria-hidden="true">
            📅
          </p>
          <h1 class="text-2xl font-black">
            Reto diario
          </h1>
          <p class="text-sm text-slate-300">
            {{ daily.total }} preguntas, las mismas para todos hoy. {{ daily.seconds }} s por pregunta; cuanto más rápido aciertes, más puntos. Un intento al día, sin costo.
          </p>
          <p v-if="streak > 0" class="text-sm font-bold text-amber-300">
            🔥 Racha de {{ streak }} {{ streak === 1 ? 'día' : 'días' }}: juega hoy para mantenerla
          </p>
          <button
            type="button"
            :disabled="busy"
            class="w-full rounded-xl bg-gradient-to-r from-blue-600 to-sky-500 py-4 text-lg font-black shadow-lg shadow-blue-500/30 hover:brightness-110 focus:outline-none focus-visible:ring-2 focus-visible:ring-cyan-300 disabled:opacity-50"
            @click="game.begin()"
          >
            Empezar
          </button>
          <p v-if="failed" class="text-sm text-red-400" role="alert">
            No se pudo conectar. Inténtalo de nuevo.
          </p>
        </div>
      </TriviaPanel>
    </template>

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
    />

    <!-- Terminado -->
    <template v-else-if="phase === 'finished'">
      <TriviaPanel>
        <div class="space-y-2 text-center">
          <p class="text-4xl" aria-hidden="true">
            🏁
          </p>
          <h1 class="text-2xl font-black">
            ¡Reto de hoy completado!
          </h1>
          <p v-if="daily.summary" class="text-lg font-bold text-sky-300">
            {{ daily.summary.score }} pts · {{ daily.summary.correct }}/{{ daily.summary.total }} aciertos · {{ seconds(daily.summary.time_ms) }}
          </p>
          <p v-if="daily.my_rank" class="text-sm text-slate-300">
            Vas en el puesto {{ daily.my_rank }} de hoy
          </p>
          <p v-if="streak > 0" class="text-sm font-bold text-amber-300">
            🔥 Racha de {{ streak }} {{ streak === 1 ? 'día' : 'días' }}. Vuelve mañana para mantenerla.
          </p>
        </div>
      </TriviaPanel>
    </template>

    <!-- Ranking del día -->
    <section v-if="phase === 'ready' || phase === 'finished'" aria-label="Ranking de hoy" class="space-y-2">
      <h2 class="text-xs font-extrabold uppercase tracking-widest text-slate-300">
        Ranking de hoy
      </h2>
      <p v-if="ranking.length === 0" class="text-sm text-slate-400">
        Nadie ha terminado el reto todavía. ¡Sé el primero!
      </p>
      <ol v-else class="space-y-1">
        <li
          v-for="row in ranking"
          :key="row.user_id"
          class="flex items-center gap-3 rounded-lg border-[1px] border-slate-500/30 bg-[#06103d] px-3 py-2 text-sm"
        >
          <span class="w-6 text-center font-black text-sky-300">{{ row.rank }}</span>
          <span class="min-w-0 flex-1 truncate font-semibold">{{ row.name }}</span>
          <span class="tabular-nums text-slate-400">{{ row.correct }} ✓ · {{ seconds(row.time_ms) }}</span>
          <span class="w-16 text-right font-black tabular-nums">{{ row.score }}</span>
        </li>
      </ol>
    </section>

    <TriviaActionLink :href="getRoute('lobby')" variant="ghost">
      Volver al lobby
    </TriviaActionLink>
  </TriviaArcadePage>
</template>
