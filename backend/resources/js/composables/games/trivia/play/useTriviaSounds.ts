import { ref } from 'vue'

export type TriviaSound = 'tick' | 'correct' | 'wrong'

const STORAGE_KEY = 'trivia.sound.enabled'

/** Preferencia por dispositivo; el almacenamiento puede no estar disponible. */
function readPreference(): boolean {
  try {
    return localStorage.getItem(STORAGE_KEY) !== '0'
  } catch {
    return true
  }
}

function writePreference(enabled: boolean): void {
  try {
    localStorage.setItem(STORAGE_KEY, enabled ? '1' : '0')
  } catch {
    // Sin almacenamiento (modo privado): la preferencia dura la sesión.
  }
}

const TONES: Record<TriviaSound, Array<{ freq: number; at: number; dur: number }>> = {
  tick: [{ freq: 880, at: 0, dur: 0.06 }],
  correct: [{ freq: 660, at: 0, dur: 0.12 }, { freq: 990, at: 0.12, dur: 0.18 }],
  wrong: [{ freq: 220, at: 0, dur: 0.25 }]
}

/**
 * Efectos cortos sintetizados con Web Audio (sin archivos que descargar).
 * El navegador solo permite sonar tras una interacción del usuario; si aún no
 * la hubo, el sonido se omite en silencio.
 */
export function useTriviaSounds() {
  const enabled = ref(readPreference())
  let context: AudioContext | null = null

  function toggle(): void {
    enabled.value = !enabled.value
    writePreference(enabled.value)
  }

  function play(sound: TriviaSound): void {
    if (!enabled.value) return
    try {
      context ??= new AudioContext()
      const startAt = context.currentTime
      for (const tone of TONES[sound]) {
        const osc  = context.createOscillator()
        const gain = context.createGain()
        osc.frequency.value = tone.freq
        gain.gain.setValueAtTime(0.08, startAt + tone.at)
        gain.gain.exponentialRampToValueAtTime(0.0001, startAt + tone.at + tone.dur)
        osc.connect(gain).connect(context.destination)
        osc.start(startAt + tone.at)
        osc.stop(startAt + tone.at + tone.dur)
      }
    } catch {
      // Audio no disponible: el juego sigue sin sonido.
    }
  }

  return { enabled, toggle, play }
}
