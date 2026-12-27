import { ref } from 'vue'

export type StopSound = 'tick' | 'start' | 'stop' | 'reveal'

const STORAGE_KEY = 'stop.sound.enabled'

/** Preferencia por dispositivo; el almacenamiento puede no estar disponible. */
function readPreference(): boolean {
  try {
    return localStorage.getItem(STORAGE_KEY) !== '0'
  } catch {
    return true
  }
}

const TONES: Record<StopSound, Array<{ freq: number; at: number; dur: number }>> = {
  tick: [{ freq: 880, at: 0, dur: 0.06 }],
  start: [{ freq: 523, at: 0, dur: 0.1 }, { freq: 784, at: 0.1, dur: 0.18 }],
  stop: [{ freq: 330, at: 0, dur: 0.12 }, { freq: 220, at: 0.12, dur: 0.25 }],
  reveal: [{ freq: 660, at: 0, dur: 0.1 }, { freq: 880, at: 0.1, dur: 0.1 }, { freq: 1100, at: 0.2, dur: 0.18 }]
}

/**
 * Efectos cortos de Stop sintetizados con Web Audio (sin archivos). El navegador solo deja sonar tras una interacción;
 * si no la hubo, se omite en silencio. Se puede silenciar y la preferencia queda en el dispositivo.
 */
export function useStopSounds() {
  const enabled = ref(readPreference())
  let context: AudioContext | null = null

  function toggle(): void {
    enabled.value = !enabled.value
    try {
      localStorage.setItem(STORAGE_KEY, enabled.value ? '1' : '0')
    } catch { /* sin almacenamiento: dura la sesión */ }
  }

  function play(sound: StopSound): void {
    if (!enabled.value) return
    try {
      context ??= new AudioContext()
      const startAt = context.currentTime
      for (const tone of TONES[sound]) {
        const osc = context.createOscillator()
        const gain = context.createGain()
        osc.frequency.value = tone.freq
        gain.gain.setValueAtTime(0.08, startAt + tone.at)
        gain.gain.exponentialRampToValueAtTime(0.0001, startAt + tone.at + tone.dur)
        osc.connect(gain).connect(context.destination)
        osc.start(startAt + tone.at)
        osc.stop(startAt + tone.at + tone.dur)
      }
    } catch { /* audio no disponible: el juego sigue sin sonido */ }
  }

  return { enabled, toggle, play }
}
