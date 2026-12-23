import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type {
  TriviaDisputesMetrics, TriviaEconomyMetrics, TriviaFunnelMetrics, TriviaQuestionsMetrics
} from '@js/types/games/trivia/metrics'

/** Métricas de Trivia: cada bloque se carga por separado y falla sin ocultar a los demás. */
export function useTriviaMetrics() {
  const questions = ref<TriviaQuestionsMetrics | null>(null)
  const funnel = ref<TriviaFunnelMetrics | null>(null)
  const economy = ref<TriviaEconomyMetrics | null>(null)
  const disputes = ref<TriviaDisputesMetrics | null>(null)
  const loading = ref(false)
  const errors = ref<Record<string, string | null>>({ questions: null, funnel: null, economy: null, disputes: null })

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
      fetchOne('disputes', disputes, from, to)
    ])
    loading.value = false
  }

  return { questions, funnel, economy, disputes, loading, errors, load }
}
