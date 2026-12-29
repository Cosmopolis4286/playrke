import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type {
  TriviaAntiCheatMetrics, TriviaDifficultyMetrics, TriviaDisputesMetrics, TriviaEconomyMetrics, TriviaFunnelMetrics,
  TriviaLatencyMetrics, TriviaPeakHoursMetrics, TriviaPowerUpsMetrics, TriviaPvpMetrics, TriviaQuestionsMetrics, TriviaResponsibleGamingMetrics, TriviaRetentionMetrics
} from '@js/types/games/trivia/metrics'

/** Métricas de Trivia: cada bloque se carga por separado y falla sin ocultar a los demás. */
export function useTriviaMetrics() {
  const questions = ref<TriviaQuestionsMetrics | null>(null)
  const funnel = ref<TriviaFunnelMetrics | null>(null)
  const economy = ref<TriviaEconomyMetrics | null>(null)
  const disputes = ref<TriviaDisputesMetrics | null>(null)
  const powerups = ref<TriviaPowerUpsMetrics | null>(null)
  const retention = ref<TriviaRetentionMetrics | null>(null)
  const anticheat = ref<TriviaAntiCheatMetrics | null>(null)
  const difficulty = ref<TriviaDifficultyMetrics | null>(null)
  const latency = ref<TriviaLatencyMetrics | null>(null)
  const peakHours = ref<TriviaPeakHoursMetrics | null>(null)
  const responsibleGaming = ref<TriviaResponsibleGamingMetrics | null>(null)
  const pvp = ref<TriviaPvpMetrics | null>(null)
  const loading = ref(false)
  const errors = ref<Record<string, string | null>>({
    questions: null, funnel: null, economy: null, disputes: null,
    powerups: null, retention: null, anticheat: null, difficulty: null, latency: null, 'peak-hours': null, 'responsible-gaming': null, pvp: null
  })

  async function fetchOne<T>(name: string, target: { value: T | null }, from: string, to: string): Promise<void> {
    try {
      target.value = (await backendClient.get<T>(`/trivia/metrics/${name}`, { params: { from, to } })).data
      errors.value[name] = null
    } catch {
      target.value = null
      errors.value[name] = 'No se pudo cargar este bloque.'
    }
  }

  async function load(from: string, to: string): Promise<void> {
    loading.value = true
    await Promise.all([
      fetchOne('questions', questions, from, to),
      fetchOne('funnel', funnel, from, to),
      fetchOne('economy', economy, from, to),
      fetchOne('disputes', disputes, from, to),
      fetchOne('powerups', powerups, from, to),
      fetchOne('retention', retention, from, to),
      fetchOne('anticheat', anticheat, from, to),
      fetchOne('difficulty', difficulty, from, to),
      fetchOne('latency', latency, from, to),
      fetchOne('peak-hours', peakHours, from, to),
      fetchOne('responsible-gaming', responsibleGaming, from, to),
      fetchOne('pvp', pvp, from, to)
    ])
    loading.value = false
  }

  return { questions, funnel, economy, disputes, powerups, retention, anticheat, difficulty, latency, peakHours, responsibleGaming, pvp, loading, errors, load }
}
