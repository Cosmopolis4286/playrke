/**
 * Composable de audio para el juego de Bingo.
 * Gestiona los tres sonidos disponibles:
 *   - next.mp3   → número sorteado
 *   - select.mp3 → celda marcada en el cartón
 *   - winner.mp3 → bingo / ganador
 *
 * El volumen del usuario se persiste en localStorage.
 * Carga lazy: el AudioContext se crea sólo cuando el usuario
 * interactúa por primera vez (política autoplay de los navegadores).
 */

import { ref, computed } from 'vue'

type SoundKey = 'next' | 'select' | 'winner' | 'tick'

const BASE = '/sounds/bingo/'
const FILES: Record<SoundKey, string> = {
  next: `${BASE}next.mp3`,
  select: `${BASE}select.mp3`,
  winner: `${BASE}winner.mp3`,
  tick: `${BASE}select.mp3`
}

// Estado compartido entre todas las instancias del composable.
// localStorage se lee de forma lazy (no a nivel de módulo) para evitar
// ReferenceError en entornos sin window (SSR, tests con jsdom no inicializado).
const _cache  = new Map<SoundKey, HTMLAudioElement>()

function _readStorage(key: string, fallback: string): string {
  return typeof localStorage !== 'undefined' ? (localStorage.getItem(key) ?? fallback) : fallback
}

const _muted  = ref(_readStorage('bingo_sound_muted', '0') === '1')
const _volume = ref(parseFloat(_readStorage('bingo_sound_vol', '0.7')))
// Narración de la ficha cantada (voz del navegador), opt-in: ayuda a quien no ve bien la pantalla.
const _narration = ref(_readStorage('bingo_narration', '0') === '1')

function _getAudio(key: SoundKey): HTMLAudioElement {
  if (!_cache.has(key)) {
    const a = new Audio(FILES[key])
    a.preload = 'auto'
    _cache.set(key, a)
  }
  return _cache.get(key)!
}

function play(key: SoundKey, volumeOverride?: number) {
  if (_muted.value) return
  try {
    const a = _getAudio(key)
    a.volume = Math.max(0, Math.min(1, volumeOverride ?? _volume.value))
    // Si ya está sonando, reinicia desde el principio
    a.currentTime = 0
    a.play().catch((err: unknown) => {
      // NotAllowedError = política de autoplay del navegador — esperado
      if (err instanceof DOMException && err.name === 'NotAllowedError') return
      console.warn('[BingoSound]', key, err)
    })
  } catch { /* ignore */ }
}

export function useBingoSound() {
  const muted  = computed({
    get: () => _muted.value,
    set: (v) => {
      _muted.value = v
      localStorage.setItem('bingo_sound_muted', v ? '1' : '0')
    }
  })

  function toggleMute() { muted.value = !muted.value }

  const narration = computed({
    get: () => _narration.value,
    set: (v) => {
      _narration.value = v
      localStorage.setItem('bingo_narration', v ? '1' : '0')
    }
  })

  function toggleNarration() { narration.value = !narration.value }

  /** Dice en voz alta la ficha cantada (solo si está activada y el navegador tiene síntesis de voz). */
  function speak(chip: number) {
    if (!_narration.value || _muted.value || typeof window === 'undefined' || !('speechSynthesis' in window)) return
    try {
      window.speechSynthesis.cancel()
      const u = new SpeechSynthesisUtterance(String(chip))
      u.lang = document.documentElement.lang || 'es'
      u.volume = Math.max(0, Math.min(1, _volume.value))
      window.speechSynthesis.speak(u)
    } catch { /* voz no disponible: el aviso visual basta */ }
  }

  /** Número sorteado — reproducir next.mp3 */
  function playNext(chip?: number) {
    play('next')
    if (chip !== undefined) speak(chip)
  }

  /** Celda marcada — reproducir select.mp3 a volumen reducido */
  function playSelect() { play('select', _volume.value * 0.65) }

  /** Bingo detectado o ganador — reproducir winner.mp3 */
  function playWinner() { play('winner') }

  /** Tick corto para los últimos segundos de la cuenta regresiva */
  function playTick() { play('tick', _volume.value * 0.4) }

  /**
   * Aviso "te falta 1": dos tonos ascendentes sintetizados (sin archivo de audio).
   * Respeta silencio y volumen; si el navegador aún no permite audio, no hace nada.
   */
  function playNear() {
    if (_muted.value || typeof window === 'undefined') return
    try {
      const Ctx = window.AudioContext
      if (!Ctx) return
      const ctx = new Ctx()
      const gain = ctx.createGain()
      gain.gain.value = Math.max(0, Math.min(1, _volume.value)) * 0.25
      gain.connect(ctx.destination)
      ;[660, 880].forEach((freq, i) => {
        const osc = ctx.createOscillator()
        osc.type = 'sine'
        osc.frequency.value = freq
        osc.connect(gain)
        osc.start(ctx.currentTime + i * 0.14)
        osc.stop(ctx.currentTime + i * 0.14 + 0.12)
      })
      setTimeout(() => { void ctx.close() }, 600)
    } catch { /* audio no disponible: el aviso visual basta */ }
  }

  /** Precargar todos los sonidos (llamar en onMounted) */
  function preload() {
    for (const k of Object.keys(FILES) as SoundKey[]) _getAudio(k)
  }

  return { muted, toggleMute, narration, toggleNarration, speak, playNext, playSelect, playWinner, playTick, playNear, preload }
}
