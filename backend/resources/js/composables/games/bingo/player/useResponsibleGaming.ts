import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type { ResponsibleGamingState } from '@js/types/games/bingo/report/player-metrics'

type Period = 'daily' | 'weekly' | 'monthly'

/**
 * Juego responsable del jugador: límites de gasto propios y autoexclusión.
 * Bajar un límite rige ya; subirlo o quitarlo espera el enfriamiento (24 h).
 */
export function useResponsibleGaming(basePath = '/bingo/responsible-gaming') {
  const state = ref<ResponsibleGamingState | null>(null)
  const loading = ref(false)
  const saving = ref(false)
  const error = ref<string | null>(null)
  const message = ref<string | null>(null)

  function failure(e: unknown, fallback: string): string {
    const data = (e as { response?: { data?: { message?: string } } })?.response?.data

    return data?.message ?? fallback
  }

  async function load(): Promise<void> {
    loading.value = true
    error.value = null
    try {
      state.value = (await backendClient.get<ResponsibleGamingState>(`${basePath}/data`)).data
    } catch (e) {
      error.value = failure(e, 'No se pudo cargar tu configuración.')
    } finally {
      loading.value = false
    }
  }

  /** `null` quita el límite del periodo. */
  async function setLimit(period: Period, value: number | null): Promise<void> {
    saving.value = true
    error.value = null
    message.value = null
    try {
      const res = await backendClient.put<ResponsibleGamingState>(`${basePath}/limits`, { [period]: value })
      state.value = res.data
      message.value = res.data.pending && period in res.data.pending
        ? `Para subir o quitar un límite hay que esperar ${res.data.cooldown_hours} h; se aplicará solo.`
        : 'Límite guardado.'
    } catch (e) {
      error.value = failure(e, 'No se pudo guardar el límite.')
    } finally {
      saving.value = false
    }
  }

  async function selfExclude(days: number): Promise<void> {
    saving.value = true
    error.value = null
    message.value = null
    try {
      state.value = (await backendClient.post<ResponsibleGamingState>(`${basePath}/self-exclude`, { days })).data
      message.value = 'Autoexclusión activada. No podrás comprar cartones ni entrar a salas de pago hasta que termine.'
    } catch (e) {
      error.value = failure(e, 'No se pudo activar la autoexclusión.')
    } finally {
      saving.value = false
    }
  }

  return { state, loading, saving, error, message, load, setLimit, selfExclude }
}
