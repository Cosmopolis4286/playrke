/**
 * Cuenta cuántas veces el jugador sale de la pestaña (la oculta, cambia de app o minimiza) mientras una pregunta está
 * abierta y cuánto tiempo pasa fuera. Es una señal débil para revisión humana: un aviso del móvil o cambiar de ventana
 * también la producen. Solo cuenta con la pregunta abierta; no mide qué hizo fuera ni lee nada de la pestaña.
 */
export interface FocusSnapshot {
  blurCount: number
  hiddenMs: number
}

export interface VisibilityDoc {
  visibilityState: 'visible' | 'hidden' | 'prerender'
  addEventListener: (type: 'visibilitychange', listener: () => void) => void
  removeEventListener: (type: 'visibilitychange', listener: () => void) => void
}

export function createFocusTracker(doc: VisibilityDoc, now: () => number = Date.now) {
  let active = false
  let blurCount = 0
  let hiddenMs = 0
  let hiddenAt: number | null = null

  function onChange(): void {
    if (doc.visibilityState === 'hidden') {
      if (active && hiddenAt === null) {
        blurCount++
        hiddenAt = now()
      }
    } else if (hiddenAt !== null) {
      hiddenMs += now() - hiddenAt
      hiddenAt = null
    }
  }

  /** Cierra el intervalo abierto (si la pestaña sigue oculta) sumándolo hasta ahora, sin cerrarlo del todo. */
  function snapshot(): FocusSnapshot {
    return { blurCount, hiddenMs: hiddenMs + (hiddenAt !== null ? now() - hiddenAt : 0) }
  }

  return {
    /** Una pregunta se abre: cuenta desde cero. */
    start(): void {
      active = true
      blurCount = 0
      hiddenMs = 0
      hiddenAt = null
    },
    /** La pregunta se cerró o se respondió: lo que pase después no cuenta. */
    stop(): void {
      onChange()
      if (hiddenAt !== null) {
        hiddenMs += now() - hiddenAt
        hiddenAt = null
      }
      active = false
    },
    snapshot,
    attach(): void { doc.addEventListener('visibilitychange', onChange) },
    detach(): void { doc.removeEventListener('visibilitychange', onChange) }
  }
}
