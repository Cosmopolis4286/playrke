<script setup lang="ts">
import { computed } from 'vue'
import { Head } from '@inertiajs/vue3'
import { getRoute } from '@js/routes/triviaRoutes'
import TriviaArcadePage from '@js/Components/games/Trivia/Arcade/TriviaArcadePage.vue'
import TriviaActionLink from '@js/Components/games/Trivia/Arcade/TriviaActionLink.vue'
import TriviaResultSummary from '@js/Components/games/Trivia/Results/TriviaResultSummary.vue'
import TriviaResultStat from '@js/Components/games/Trivia/Results/TriviaResultStat.vue'
import TriviaPrizeNotice from '@js/Components/games/Trivia/Results/TriviaPrizeNotice.vue'
import TriviaBattleSummary from '@js/Components/games/Trivia/Results/TriviaBattleSummary.vue'
import TriviaStandings, { type TriviaStandingEntry } from '@js/Components/games/Trivia/Results/TriviaStandings.vue'
import type { BattleSummary } from '@js/types/trivia'
import { accuracyPercent, accuracyTone, resultHeadline } from '@js/Components/games/Trivia/Results/resultsPresentation'

interface Props {
  game: {
    id: string
    roomTitle: string
    totalQuestions: number
    correctAnswers: number
    finalScore: number
    rank: number
    totalPlayers: number
    wonPrize?: number | null
    /** La sala tenía premio (fijo o bote): distingue "no ganaste" de "sin premio". */
    hasPrize?: boolean
  }
  player: {
    id: string
    name: string
    avatar?: string
  }
  topPlayers: TriviaStandingEntry[]
  /** Resumen de batalla propio (solo salas Battle). */
  battle?: BattleSummary | null
}

const props = defineProps<Props>()

const formatMoney = (amount: number) =>
  new Intl.NumberFormat('es-BO', { style: 'currency', currency: 'BOB', minimumFractionDigits: 2 }).format(amount)

const accuracy = computed(() => accuracyPercent(props.game))
const headline = computed(() => resultHeadline(props.game, props.player.name))
const prizeAmount = computed(() => (props.game.wonPrize && props.game.wonPrize > 0 ? formatMoney(props.game.wonPrize) : null))
</script>

<template>
  <Head title="Resultados - El Poder del Saber" />

  <TriviaArcadePage>
    <p class="-mt-2 text-center text-[11px] font-black uppercase tracking-[0.3em] text-cyan-300">
      Resultados finales
    </p>

    <TriviaResultSummary :headline="headline" :rank="game.rank" :total-players="game.totalPlayers">
      <div class="grid grid-cols-3 gap-2">
        <TriviaResultStat :value="game.correctAnswers" label="Correctas" tone="good" />
        <TriviaResultStat :value="game.finalScore" label="Puntos" />
        <TriviaResultStat :value="`${accuracy}%`" label="Precisión" :tone="accuracyTone(accuracy)" />
      </div>

      <TriviaPrizeNotice v-if="prizeAmount || game.hasPrize" :amount="prizeAmount" />
    </TriviaResultSummary>

    <TriviaBattleSummary v-if="battle" :summary="battle" />

    <TriviaStandings :entries="topPlayers" />

    <div class="space-y-3">
      <TriviaActionLink :href="getRoute('lobby')" variant="primary">
        🎮 Jugar otra partida
      </TriviaActionLink>
      <TriviaActionLink :href="getRoute('leaderboard')">
        📊 Ver ranking global
      </TriviaActionLink>
      <TriviaActionLink :href="getRoute('stats')" variant="ghost">
        📈 Mis estadísticas
      </TriviaActionLink>
    </div>
  </TriviaArcadePage>
</template>
