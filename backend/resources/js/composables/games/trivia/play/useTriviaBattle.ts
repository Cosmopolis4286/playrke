import { computed, onMounted, onUnmounted, ref } from 'vue'
import { getEchoInstance } from '@js/plugins/echo'
import { triviaPlayApi } from './triviaPlayApi'
import type {
  BattleAbilityInfo, BattleAbilityKey, BattleAttackAnnouncement, BattleEffect, BattleOpponent, BattleSnapshot,
  WsBattleAnnouncement, WsBattleHint, WsBattleState
} from '@js/types/trivia'

const EVENT = '.trivia.battle.state'
const HINT_EVENT = '.trivia.battle.hint'
const ANNOUNCE_EVENT = '.trivia.battle.announcement'
const MAX_ANNOUNCEMENTS = 3

const EFFECT_LABELS: Record<string, string> = {
  double_points: 'Apuesta: puntos x2',
  hint: 'Pista activa',
  immunity: 'Inmune',
  sabotage: 'Sabotaje: -30% puntos',
  shield: 'Escudo',
  time_drain: 'Reloj: menos tiempo'
}

function newKey(): string {
  const id = (globalThis.crypto?.randomUUID?.() ?? `${Date.now()}${Math.random().toString(36).slice(2)}`).replace(/[^A-Za-z0-9]/g, '')
  return `ab${id}`.slice(0, 36)
}

/**
 * Estado de Trivia Battle visto por el jugador. El servidor es la autoridad:
 * aquí solo se muestra lo que llega por el canal privado y se solicitan
 * habilidades (el servidor valida energía, enfriamiento y ventana de tiempo).
 */
export function useTriviaBattle(
  snapshot: BattleSnapshot | null | undefined,
  gameId: string,
  playerId: string,
  roomId: string,
  playerName: string,
  getQuestion: () => { id: string; index: number } | null
) {
  const enabled = computed(() => !!snapshot)
  const energy = ref(snapshot?.energy ?? 0)
  const maxEnergy = snapshot?.max_energy ?? 100
  const effects = ref<BattleEffect[]>(snapshot?.effects ?? [])
  const cooldowns = ref<Record<string, number>>({ ...(snapshot?.cooldowns ?? {}) })
  const abilities: BattleAbilityInfo[] = snapshot?.abilities ?? []
  const opponents: BattleOpponent[] = snapshot?.opponents ?? []
  const limitsByQuestion = new Map<number, number>()

  const hints = ref<Record<string, number[]>>(
    snapshot?.hint ? { [snapshot.hint.question_id]: snapshot.hint.hidden_indexes } : {}
  )
  const announcements = ref<string[]>([])

  const pending = ref<BattleAbilityKey | null>(null)
  const message = ref<{ tone: 'success' | 'danger'; text: string } | null>(null)
  /** Habilidades ya lanzadas en la pregunta actual (una por pregunta). */
  const usedOnQuestion = ref<string | null>(null)

  const effectLabels = computed(() => effects.value.map(e => EFFECT_LABELS[e.type] ?? e.type))

  /** Plazo personal (ms) de una pregunta, si el servidor lo recortó. */
  function timeLimitFor(questionIndex: number): number | null {
    return limitsByQuestion.get(questionIndex) ?? null
  }

  function onState(data: WsBattleState): void {
    if (data.game_id !== gameId) return
    energy.value = data.energy
    effects.value = data.effects
    limitsByQuestion.set(data.question_index, data.time_limit_ms)
  }

  /** Opciones que la Pista oculta en una pregunta (vacío si no hay). */
  function hintFor(questionId: string | undefined): number[] {
    return questionId ? (hints.value[questionId] ?? []) : []
  }

  function onHint(data: WsBattleHint): void {
    if (data.game_id !== gameId) return
    hints.value = { ...hints.value, [data.question_id]: data.hidden_indexes }
  }

  function nameOf(id: string | null): string {
    if (!id) return 'alguien'
    if (id === playerId) return 'ti'
    return opponents.find(o => o.id === id)?.name ?? 'un rival'
  }

  function describe(a: BattleAttackAnnouncement): string {
    const actor = a.actor_id === playerId ? 'Tú' : nameOf(a.actor_id)
    const target = nameOf(a.target_id)
    if (a.outcome === 'blocked_by_shield') return `${actor} usó ${a.label} sobre ${target}, pero el escudo lo bloqueó`
    if (a.outcome === 'blocked_by_immunity') return `${actor} usó ${a.label} sobre ${target}, pero es inmune`
    if (a.outcome === 'applied') return `${actor} usó ${a.label} sobre ${target}`
    return `${actor} intentó ${a.label} sobre ${target} sin efecto`
  }

  function onAnnouncement(data: WsBattleAnnouncement): void {
    if (data.game_id !== gameId) return
    announcements.value = [...data.attacks.map(describe), ...announcements.value].slice(0, MAX_ANNOUNCEMENTS)
  }

  function cooldownLeft(ability: BattleAbilityInfo): number {
    const q = getQuestion()
    const until = cooldowns.value[ability.key]
    if (!q || until === undefined) return 0
    return Math.max(0, until - q.index)
  }

  function canUse(ability: BattleAbilityInfo, canAct: boolean): boolean {
    const q = getQuestion()
    return enabled.value && canAct && !!q && pending.value === null && usedOnQuestion.value !== q.id
      && energy.value >= ability.cost && cooldownLeft(ability) === 0
  }

  /** Se llama al abrir cada pregunta. */
  function onNewQuestion(): void {
    usedOnQuestion.value = null
    message.value = null
  }

  async function activate(ability: BattleAbilityInfo, targetId: string | null): Promise<boolean> {
    const q = getQuestion()
    if (!q || pending.value) return false
    pending.value = ability.key
    message.value = null
    try {
      const res = await triviaPlayApi.useBattleAbility(gameId, ability.key, q.id, targetId, newKey())
      if (!res.ok || !res.data.success) {
        message.value = { tone: 'danger', text: res.data.message ?? 'No se pudo usar la habilidad.' }
        return false
      }
      if (typeof res.data.energy === 'number') energy.value = res.data.energy
      cooldowns.value = { ...cooldowns.value, [ability.key]: q.index + ability.cooldown }
      usedOnQuestion.value = q.id
      message.value = { tone: 'success', text: `${ability.label} lista: se aplica en la próxima pregunta.` }
      return true
    } catch {
      message.value = { tone: 'danger', text: 'Sin conexión. Inténtalo de nuevo.' }
      return false
    } finally {
      pending.value = null
    }
  }

  const echo = getEchoInstance()
  onMounted(() => {
    if (!enabled.value) return
    try {
      echo.private(`trivia.player.${playerId}`).listen(EVENT, onState).listen(HINT_EVENT, onHint)
      echo.channel(`trivia.room.${roomId}`).listen(ANNOUNCE_EVENT, onAnnouncement)
    } catch { /* sin tiempo real */ }
  })
  onUnmounted(() => {
    try { echo.private(`trivia.player.${playerId}`).stopListening(EVENT, onState).stopListening(HINT_EVENT, onHint) } catch { /* ya cerrado */ }
    try { echo.channel(`trivia.room.${roomId}`).stopListening(ANNOUNCE_EVENT, onAnnouncement) } catch { /* ya cerrado */ }
  })

  return {
    enabled, energy, maxEnergy, effects, effectLabels, abilities, opponents, pending, message,
    timeLimitFor, hintFor, announcements, cooldownLeft, canUse, activate, onNewQuestion
  }
}
