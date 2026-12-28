import { getRoute } from '@js/routes/triviaRoutes'
import type { FocusSnapshot } from './focusTracker'
import type { BattleAbilityKey, PowerUpResponse, PowerUpType } from '@js/types/trivia'

export type QuestionReportReason = 'wrong_answer' | 'unclear' | 'outdated' | 'offensive' | 'other'

export interface ApiResult<T> {
  ok: boolean
  status: number
  data: T
}

function headers(): Record<string, string> {
  const csrf = (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement | null)?.content ?? ''
  return {
    'Content-Type': 'application/json',
    'Accept': 'application/json',
    'X-Requested-With': 'XMLHttpRequest',
    'X-CSRF-TOKEN': csrf
  }
}

export async function postJson<T>(url: string, body?: unknown): Promise<ApiResult<T>> {
  const res = await fetch(url, {
    method: 'POST',
    headers: headers(),
    body: body === undefined ? undefined : JSON.stringify(body)
  })
  const data = await res.json().catch(() => ({ success: false })) as T
  return { ok: res.ok, status: res.status, data }
}

/** navigator.connection.effectiveType ('slow-2g' | '2g' | '3g' | '4g'), o undefined si el navegador no lo expone. */
export function connectionType(): string | undefined {
  const nav = (typeof navigator === 'undefined' ? undefined : navigator) as (Navigator & { connection?: { effectiveType?: string } }) | undefined
  return nav?.connection?.effectiveType
}

/** Confirmación de respuesta: el resultado llega por el canal privado al cerrar la pregunta. */
export interface AnswerAccepted {
  success: boolean
  message?: string
  question_id?: string
  accepted?: boolean
  is_late?: boolean
  /** Cuántos llevan respondida la pregunta y cuántos juegan (aproximado, del contador de caché). */
  answered_count?: number | null
  players?: number | null
}

/** Resultado propio de la pregunta recién cerrada (GET my-result). */
export interface MyResultResponse {
  success: boolean
  answered?: boolean
  is_correct?: boolean
  points_earned?: number
  correct_option_index?: number
  current_score?: number
  question_id?: string
}

async function getJson<T>(url: string): Promise<ApiResult<T>> {
  const res = await fetch(url, { headers: headers(), credentials: 'same-origin' })
  const data = await res.json().catch(() => ({ success: false })) as T
  return { ok: res.ok, status: res.status, data }
}

/** Endpoints del juego en vivo de Trivia. */
export const triviaPlayApi = {
  submitAnswer(gameId: string, questionId: string, optionIndex: number, responseTimeMs: number, focus?: FocusSnapshot) {
    return postJson<AnswerAccepted>(getRoute('gameAnswer', { gameId }), {
      question_id: questionId,
      selected_option_index: optionIndex,
      // Informativo: el servidor mide el tiempo real con su propio reloj.
      response_time_ms: Math.max(0, Math.round(responseTimeMs)),
      // Tipo de conexión que expone el navegador (no todos lo hacen); el servidor solo guarda valores conocidos.
      network_type: connectionType(),
      // Salidas de la pestaña con la pregunta abierta (señal débil para revisión humana).
      blur_count: focus ? Math.min(50, focus.blurCount) : undefined,
      hidden_ms: focus ? Math.min(600_000, Math.round(focus.hiddenMs)) : undefined
    })
  },

  getMyResult(gameId: string, questionId: string) {
    return getJson<MyResultResponse>(`${getRoute('gameMyResult', { gameId })}?question_id=${encodeURIComponent(questionId)}`)
  },

  reportQuestion(gameId: string, questionId: string, reason: QuestionReportReason, note?: string) {
    return postJson<{ success: boolean, already_reported?: boolean, message?: string }>(getRoute('gameReportQuestion', { gameId }), {
      question_id: questionId,
      reason,
      note: note || undefined
    })
  },

  usePowerUp(gameId: string, type: PowerUpType) {
    return postJson<PowerUpResponse>(getRoute('gamePowerUp', { gameId }), { type })
  },

  useBattleAbility(gameId: string, ability: BattleAbilityKey, questionId: string, targetPlayerId: string | null, idempotencyKey: string) {
    return postJson<{ success: boolean; message?: string; energy?: number; applies_from_question?: number }>(
      getRoute('gameBattleAbility', { gameId }),
      {
        ability,
        question_id: questionId,
        idempotency_key: idempotencyKey,
        ...(targetPlayerId ? { target_player_id: targetPlayerId } : {})
      }
    )
  },

  setPaused(gameId: string, paused: boolean) {
    return postJson<{ success: boolean }>(getRoute(paused ? 'gamePause' : 'gameResume', { gameId }))
  }
}
