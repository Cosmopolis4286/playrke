import type { StopInvitation, StopLiveRoom, StopLobbyMeta, StopLobbyRoom, StopMetricsPayload, StopStatsPayload } from '@js/types/stop'

export interface StopApiResult<T> { ok: boolean; status: number; data: T }

function headers(): Record<string, string> {
  const csrf = (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement | null)?.content ?? ''
  return { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrf }
}

async function call<T>(method: string, url: string, body?: unknown): Promise<StopApiResult<T>> {
  try {
    const res = await fetch(url, { method, headers: headers(), body: body === undefined ? undefined : JSON.stringify(body) })
    const data = await res.json().catch(() => ({ success: false })) as T
    return { ok: res.ok, status: res.status, data }
  } catch {
    // Sin red: no se lanza, se devuelve un resultado fallido (status 0) para que el llamador reintente o avise.
    return { ok: false, status: 0, data: { success: false } as T }
  }
}

type Msg = { success: boolean; message?: string }

export const stopApi = {
  show: <T>(gameId: string) => call<T>('GET', `/stop/games/${gameId}`),
  create: (payload: Record<string, unknown>) => call<Msg & { game_id?: string; code?: string }>('POST', '/stop/games', payload),
  lobby: (params: { q?: string; locale?: string; page?: number } = {}) => {
    const query = new URLSearchParams()
    if (params.q) query.set('q', params.q)
    if (params.locale) query.set('locale', params.locale)
    if (params.page && params.page > 1) query.set('page', String(params.page))
    const qs = query.toString()
    return call<Msg & { rooms?: StopLobbyRoom[]; meta?: StopLobbyMeta; live?: StopLiveRoom[] }>('GET', `/stop/lobby${qs ? `?${qs}` : ''}`)
  },
  stats: () => call<Msg & Partial<StopStatsPayload>>('GET', '/stop/stats'),
  invitations: () => call<Msg & { invitations?: StopInvitation[] }>('GET', '/stop/invitations'),
  invite: (gameId: string, username: string) => call<Msg>('POST', `/stop/games/${gameId}/invitations`, { username }),
  acceptInvitation: (id: string) => call<Msg & { game_id?: string }>('POST', `/stop/invitations/${id}/accept`),
  declineInvitation: (id: string) => call<Msg>('POST', `/stop/invitations/${id}/decline`),
  joinGame: (gameId: string) => call<Msg & { game_id?: string }>('POST', `/stop/games/${gameId}/join`),
  practice: (payload: Record<string, unknown>) => call<Msg & { game_id?: string }>('POST', '/stop/practice', payload),
  join: (code: string) => call<Msg & { game_id?: string }>('POST', '/stop/join', { code }),
  rematch: (gameId: string) => call<Msg & { game_id?: string }>('POST', `/stop/games/${gameId}/rematch`),
  joinRematch: (gameId: string) => call<Msg & { game_id?: string }>('POST', `/stop/games/${gameId}/rematch/join`),
  reportAnswer: (answerId: string, reason: 'offensive' | 'spam' | 'other') => call<Msg & { hidden?: boolean }>('POST', `/stop/answers/${answerId}/report`, { reason }),
  kick: (gameId: string, userId: string) => call<Msg>('POST', `/stop/games/${gameId}/players/${userId}/kick`),
  adminCloseRoom: (gameId: string) => call<Msg>('POST', `/stop/admin/rooms/${gameId}/close`),
  adminRemovePlayer: (gameId: string, userId: string) => call<Msg>('POST', `/stop/admin/rooms/${gameId}/players/${userId}/remove`),
  start: (gameId: string) => call<Msg>('POST', `/stop/games/${gameId}/start`),
  cancel: (gameId: string) => call<Msg>('POST', `/stop/games/${gameId}/cancel`),
  leave: (gameId: string) => call<Msg>('POST', `/stop/games/${gameId}/leave`),
  answer: (roundId: string, categoryId: string, text: string) => call<Msg>('PUT', `/stop/rounds/${roundId}/answer`, { category_id: categoryId, text }),
  vote: (wordId: string, vote: 'approve' | 'reject') => call<Msg & { status?: string }>('POST', `/stop/words/${wordId}/vote`, { vote }),
  metrics: (days: number) => call<StopMetricsPayload & Msg>('GET', `/stop/admin/metrics/data?days=${days}`),
  moderate: (wordId: string, status: 'approved' | 'rejected') => call<Msg>('PUT', `/stop/admin/words/${wordId}`, { status }),
  stop: (roundId: string) => call<Msg>('POST', `/stop/rounds/${roundId}/stop`)
}
