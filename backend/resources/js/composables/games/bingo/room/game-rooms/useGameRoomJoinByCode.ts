import { ref } from 'vue'
import { router } from '@inertiajs/vue3'
import backendClient from '@/js/plugins/axios'

/**
 * Estado y lógica del modal "Tengo un código" — resuelve una sala privada a
 * partir de su código de acceso (sin conocer su ID de antemano) y redirige
 * a su lobby en caso de éxito.
 */
export function useGameRoomJoinByCode() {
  const isOpen = ref(false)
  const loading = ref(false)
  const error = ref<string | null>(null)
  const redirecting = ref(false)

  function open(): void {
    isOpen.value = true
    error.value = null
  }

  function close(): void {
    isOpen.value = false
  }

  async function submit(accessCode: string, password: string): Promise<void> {
    if (!accessCode || !password) return

    loading.value = true
    error.value = null

    try {
      const { data } = await backendClient.post<{ verified: boolean; room_route_key: string | null }>(
        '/bingo/game-rooms/join-by-code',
        { access_code: accessCode, password }
      )

      if (data.verified && data.room_route_key) {
        redirecting.value = true
        router.visit(`/bingo/${data.room_route_key}/lobby`, {
          data: { src: 'code' },
          onFinish: () => { redirecting.value = false }
        })
      } else {
        // Mensaje deliberadamente genérico — el backend tampoco distingue
        // "código no existe" vs "contraseña incorrecta" (evita enumeración).
        error.value = 'Código o contraseña incorrectos.'
      }
    } catch (err) {
      // 429: demasiados intentos — el backend explica cuánto esperar.
      const response = (err as { response?: { status?: number, data?: { message?: string } } })?.response
      error.value = response?.status === 429 && response.data?.message
        ? response.data.message
        : 'No se pudo verificar el acceso. Intenta de nuevo.'
    } finally {
      loading.value = false
    }
  }

  return {
    isOpen,
    loading,
    error,
    redirecting,
    open,
    close,
    submit
  }
}
