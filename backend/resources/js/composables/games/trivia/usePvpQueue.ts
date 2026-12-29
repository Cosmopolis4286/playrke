import { computed, onBeforeUnmount, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { getRoute } from '@js/routes/triviaRoutes'
import type { PvpPayout, PvpPreview, PvpStatus } from '@js/types/games/trivia/pvp'

const POLL_MS = 2500

function headers(): Record<string, string> {
  const csrf = (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement | null)?.content ?? ''
  return { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrf }
}

/** Pozo, comisión y premios de una mesa: el mismo cálculo que hace el servidor al cobrar. */
export function pvpPreview(entry: number, size: number, rakePercent: number, split: PvpPayout[] | undefined): PvpPreview {
  const pot = Math.round(entry * size * 100) / 100
  const rake = Math.round(pot * rakePercent) / 100
  const net = Math.round((pot - rake) * 100) / 100
  const shares = split && split.length > 0 ? split : [{ rank: 1, percent: 1 }]
  return {
    opponents: size - 1,
    pot,
    rake,
    net,
    prizes: shares.map(s => ({ rank: s.rank, amount: Math.round(net * s.percent * 100) / 100 }))
  }
}

/** Buscar mesa de Trivia PvP: encola, consulta el estado cada pocos segundos y entra a la partida al emparejarse. */
export function usePvpQueue(initial: PvpStatus | null) {
  const status = ref<PvpStatus | null>(initial)
  const busy = ref(false)
  const error = ref<string | null>(null)
  let timer: ReturnType<typeof setInterval> | null = null

  const searching = computed(() => status.value?.status === 'searching' || status.value?.status === 'matching')

  function stopPolling(): void {
    if (timer) clearInterval(timer)
    timer = null
  }

  async function refresh(): Promise<void> {
    const res = await fetch(getRoute('pvpStatus'), { headers: headers() }).catch(() => null)
    if (!res?.ok) return
    const body = await res.json() as { status: PvpStatus | null }
    status.value = body.status
    if (body.status?.status === 'matched' && body.status.game_id) {
      stopPolling()
      router.visit(getRoute('play').replace('{gameId}', body.status.game_id))
    } else if (!searching.value) {
      stopPolling()
    }
  }

  function startPolling(): void {
    stopPolling()
    timer = setInterval(() => { void refresh() }, POLL_MS)
  }

  /** Envía la petición de búsqueda/reto y, si el servidor la acepta, empieza a consultar el estado. */
  async function submit(url: string, payload: Record<string, unknown>): Promise<void> {
    busy.value = true
    error.value = null
    const res = await fetch(url, { method: 'POST', headers: headers(), body: JSON.stringify(payload) }).catch(() => null)
    const body = await res?.json().catch(() => null) as { message?: string, status?: PvpStatus } | null
    busy.value = false
    if (!res?.ok) {
      error.value = body?.message ?? 'No se pudo completar la acción. Inténtalo de nuevo.'
      return
    }
    status.value = body?.status ?? null
    startPolling()
  }

  const search = (currencyId: string, entry: number, size: number) =>
    submit(getRoute('pvpQueue'), { currency_id: currencyId, entry, size })

  /** Crea un reto por código: el jugador espera y comparte el código con sus amigos. */
  const createChallenge = (currencyId: string, entry: number, size: number) =>
    submit(getRoute('pvpChallenge'), { currency_id: currencyId, entry, size })

  const joinChallenge = (code: string) => submit(getRoute('pvpChallengeJoin'), { code })

  async function cancel(): Promise<void> {
    stopPolling()
    await fetch(getRoute('pvpQueue'), { method: 'DELETE', headers: headers() }).catch(() => null)
    status.value = null
  }

  if (searching.value) startPolling()
  onBeforeUnmount(stopPolling)

  return { status, busy, error, searching, search, createChallenge, joinChallenge, cancel }
}
