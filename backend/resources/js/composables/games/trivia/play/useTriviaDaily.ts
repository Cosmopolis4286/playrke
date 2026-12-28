import { ref, computed, onUnmounted } from 'vue'
import { router } from '@inertiajs/vue3'
import { getRoute } from '@js/routes/triviaRoutes'
import { postJson } from './triviaPlayApi'

export interface DailyQuestion {
  id: string
  index: number
  total: number
  text: string
  image: string | null
  options: string[]
  deadline_ms: number
  seconds_left: number
  server_now_ms: number
}

export interface DailyRankRow { rank: number, user_id: string, name: string, score: number, correct: number, time_ms: number }

export interface DailyState {
  available: boolean
  reason?: 'disabled' | 'no_questions'
  date?: string
  total?: number
  seconds?: number
  status?: 'new' | 'playing' | 'between' | 'finished'
  answered?: number
  question?: DailyQuestion | null
  summary?: { score: number, correct: number, total: number, time_ms: number } | null
  streak?: number
  ranking?: DailyRankRow[]
  my_rank?: number | null
}

export interface DailyResult {
  question_id: string
  is_correct: boolean
  timed_out: boolean
  points: number
  correct_option_index: number
  explanation: string | null
  finished: boolean
  score: number
  /** Solo en la práctica: lo que hizo cada bot en esta pregunta y la clasificación tras ella. */
  bots?: { name: string, is_correct: boolean, points: number, time_ms: number }[]
  standings?: { name: string, score: number, is_you: boolean }[]
  position?: number | null
}

/** Lo mínimo que necesita el ciclo de pregunta de cualquier modo en solitario (reto diario, práctica). */
export interface SoloInitial {
  available: boolean
  status?: string
  question?: DailyQuestion | null
}

/** Rutas (claves de triviaRoutes) con las que habla cada modo. */
export interface SoloRoutes { begin: 'dailyBegin' | 'practiceBegin', answer: 'dailyAnswer' | 'practiceAnswer' }

/** Fase de la pantalla: sin reto, listo para empezar, jugando una pregunta, viendo su resultado, o terminado. */
export type DailyPhase = 'unavailable' | 'ready' | 'playing' | 'result' | 'finished'

/**
 * Ciclo de preguntas en solitario (reto diario y práctica): el servidor reparte las preguntas de una en una y mide el tiempo; aquí solo se pinta y se envía.
 * El reloj se alinea con el del servidor con la hora que llega junto a cada pregunta.
 */
export function useTriviaDaily(initial: SoloInitial, routes: SoloRoutes = { begin: 'dailyBegin', answer: 'dailyAnswer' }) {
  const phase = ref<DailyPhase>(
    !initial.available ? 'unavailable' : initial.status === 'finished' ? 'finished' : initial.question ? 'playing' : 'ready'
  )
  const question = ref<DailyQuestion | null>(initial.question ?? null)
  const result = ref<DailyResult | null>(null)
  const selected = ref<number | null>(null)
  const busy = ref(false)
  const failed = ref(false)
  const now = ref(Date.now())
  let offset = question.value ? question.value.server_now_ms - Date.now() : 0

  const timer = setInterval(() => { now.value = Date.now() }, 250)
  onUnmounted(() => clearInterval(timer))

  const timeLeft = computed(() => {
    if (phase.value !== 'playing' || !question.value) return null
    return Math.max(0, Math.ceil((question.value.deadline_ms - (now.value + offset)) / 1000))
  })

  /** Pide la pregunta que toca (empezar, o pasar a la siguiente) y arranca su tiempo. */
  async function begin(): Promise<void> {
    if (busy.value) return
    busy.value = true
    failed.value = false
    try {
      const res = await postJson<{ success: boolean, question?: DailyQuestion }>(getRoute(routes.begin))
      if (res.ok && res.data.question) {
        question.value = res.data.question
        offset = res.data.question.server_now_ms - Date.now()
        selected.value = null
        result.value = null
        phase.value = 'playing'
      } else {
        router.reload({ only: ['daily'] })
      }
    } catch {
      failed.value = true
    } finally {
      busy.value = false
    }
  }

  /** `option` = -1 al agotarse el tiempo. */
  async function answer(option: number): Promise<void> {
    if (busy.value || phase.value !== 'playing' || !question.value) return
    busy.value = true
    failed.value = false
    selected.value = option >= 0 ? option : null
    try {
      const res = await postJson<DailyResult & { success: boolean }>(getRoute(routes.answer), {
        question_id: question.value.id,
        selected_option_index: option
      })
      if (res.ok) {
        result.value = res.data
        phase.value = 'result'
      } else if (res.status === 409) {
        router.reload({ only: ['daily'] })
      } else {
        failed.value = true
      }
    } catch {
      failed.value = true
    } finally {
      busy.value = false
    }
  }

  /** Tras el resultado: la pregunta siguiente, o la pantalla final con el ranking si era la última. */
  async function next(): Promise<void> {
    if (result.value?.finished) {
      router.reload({ only: ['daily'], onSuccess: () => { phase.value = 'finished' } })
      return
    }
    await begin()
  }

  return { phase, question, result, selected, busy, failed, timeLeft, begin, answer, next }
}
