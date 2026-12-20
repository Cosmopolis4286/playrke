<script setup lang="ts">
import { onBeforeUnmount, ref } from 'vue'
import backendClient from '@/js/plugins/axios'

/**
 * Reacciones rápidas de sala: una barra de emojis y una capa de emojis que
 * flotan cuando cualquier jugador reacciona (llegan por el canal de la sala,
 * sin identidad). El servidor limita la frecuencia; aquí solo se evita el
 * doble toque y se respeta `prefers-reduced-motion`.
 */
interface Props {
  /** Prefijo de API del juego: `/bingo/${room}` o `/bingo/external/${link}`. */
  apiBase: string
  disabled?: boolean
}

const props = withDefaults(defineProps<Props>(), { disabled: false })

const EMOJIS = ['👏', '🎉', '🔥', '😮', '🍀', '😂'] as const
const COOLDOWN_MS = 2000
const MAX_FLOATING = 12

interface Floating { id: number; emoji: string; left: number }

const floating = ref<Floating[]>([])
const cooling = ref(false)
let seq = 0
const timers = new Set<number>()

const reducedMotion = typeof window !== 'undefined'
  && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches

/** Muestra un emoji flotando (propio o de otro jugador). */
function show(emoji: string): void {
  if (reducedMotion) return
  if (floating.value.length >= MAX_FLOATING) floating.value.shift()
  const item: Floating = { id: ++seq, emoji, left: 8 + Math.random() * 84 }
  floating.value.push(item)
  const t = window.setTimeout(() => {
    floating.value = floating.value.filter(f => f.id !== item.id)
    timers.delete(t)
  }, 2600)
  timers.add(t)
}

async function send(emoji: string): Promise<void> {
  if (cooling.value || props.disabled) return
  cooling.value = true
  window.setTimeout(() => { cooling.value = false }, COOLDOWN_MS)
  try {
    await backendClient.post(`${props.apiBase}/react`, { emoji })
    // Al emisor también le llega el broadcast; no se duplica el efecto localmente.
  } catch {
    // Silencioso: una reacción perdida no merece interrumpir la partida.
  }
}

onBeforeUnmount(() => { timers.forEach(t => clearTimeout(t)); timers.clear() })

defineExpose({ show })
</script>

<template>
  <div class="rr" role="group" aria-label="Reacciones de la sala">
    <div class="rr__layer" aria-hidden="true">
      <span
        v-for="f in floating"
        :key="f.id"
        class="rr__float"
        :style="{ left: f.left + '%' }"
      >{{ f.emoji }}</span>
    </div>
    <div class="rr__bar">
      <button
        v-for="e in EMOJIS"
        :key="e"
        type="button"
        class="rr__btn"
        :disabled="cooling || disabled"
        :aria-label="`Reaccionar con ${e}`"
        @click="send(e)"
      >
        {{ e }}
      </button>
    </div>
  </div>
</template>

<style scoped>
.rr { position: relative; margin: 8px 0; }
.rr__bar { display: flex; gap: 6px; justify-content: center; flex-wrap: wrap; }
.rr__btn {
  font-size: 20px; line-height: 1; padding: 6px 10px; border-radius: 999px;
  border: 1px solid var(--ds-border, rgba(255, 255, 255, .15));
  background: var(--ds-surface, rgba(255, 255, 255, .06)); cursor: pointer;
  transition: transform .12s ease, opacity .12s ease;
}
.rr__btn:hover:not(:disabled) { transform: scale(1.15); }
.rr__btn:disabled { opacity: .45; cursor: default; }
.rr__layer { position: absolute; inset: auto 0 100% 0; height: 140px; pointer-events: none; overflow: hidden; }
.rr__float { position: absolute; bottom: 0; font-size: 28px; animation: rr-rise 2.6s ease-out forwards; }
@keyframes rr-rise {
  from { transform: translateY(0) scale(.8); opacity: 0; }
  15%  { opacity: 1; }
  to   { transform: translateY(-130px) scale(1.2); opacity: 0; }
}
@media (prefers-reduced-motion: reduce) { .rr__float { animation: none; } }
</style>
