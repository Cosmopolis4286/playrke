import { computed, onMounted, onUnmounted, ref, type Ref } from 'vue'
import { formatCountdown, formatStartLabel } from '@js/Components/games/Trivia/Room/roomCountdown'

/**
 * Hora de inicio programada de la sala y cuenta regresiva viva (1 s).
 * Sin hora programada ambos valores son null (la sala inicia a mano).
 */
export function useScheduledCountdown(scheduledAt: Ref<string | null>) {
  const now = ref(Date.now())
  let timer: ReturnType<typeof setInterval> | null = null

  const startLabel = computed(() => (scheduledAt.value ? formatStartLabel(scheduledAt.value) : null))

  const countdown = computed(() => {
    if (!scheduledAt.value) return null
    return formatCountdown(Math.round((new Date(scheduledAt.value).getTime() - now.value) / 1000))
  })

  onMounted(() => { timer = setInterval(() => { now.value = Date.now() }, 1000) })
  onUnmounted(() => { if (timer) clearInterval(timer) })

  return { startLabel, countdown }
}
