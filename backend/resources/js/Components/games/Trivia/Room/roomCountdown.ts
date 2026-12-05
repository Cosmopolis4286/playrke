/** Cuenta regresiva hasta el inicio programado: "Iniciando…", "12:05" o "2 h 30 min". */
export function formatCountdown(secondsLeft: number): string {
  if (secondsLeft <= 0) return 'Iniciando…'

  const hours = Math.floor(secondsLeft / 3600)
  const minutes = Math.floor((secondsLeft % 3600) / 60)
  const seconds = secondsLeft % 60

  return hours > 0 ? `${hours} h ${minutes} min` : `${minutes}:${String(seconds).padStart(2, '0')}`
}

/** Fecha de inicio legible ("sáb, 5 dic, 08:30 p. m."). */
export function formatStartLabel(iso: string, locale = 'es-VE'): string {
  return new Date(iso).toLocaleString(locale, {
    weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit'
  })
}
