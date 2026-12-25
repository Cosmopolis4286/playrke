<script setup lang="ts">
import { computed, ref } from 'vue'
import type { BattleAbilityInfo, BattleOpponent } from '@js/types/trivia'

const props = defineProps<{
  energy: number
  maxEnergy: number
  abilities: BattleAbilityInfo[]
  opponents: BattleOpponent[]
  effectLabels: string[]
  announcements: string[]
  message: { tone: 'success' | 'danger'; text: string } | null
  pending: string | null
  /** Habilidades que se pueden lanzar ahora (energía, enfriamiento, ventana). */
  canUse: (ability: BattleAbilityInfo) => boolean
  cooldownLeft: (ability: BattleAbilityInfo) => number
}>()

const emit = defineEmits<{ (e: 'activate', ability: BattleAbilityInfo, targetId: string | null): void }>()

const choosing = ref<BattleAbilityInfo | null>(null)
const percent = computed(() => Math.min(100, Math.round((props.energy / Math.max(1, props.maxEnergy)) * 100)))

function pick(ability: BattleAbilityInfo): void {
  if (!props.canUse(ability)) return
  if (!ability.requires_target) {
    emit('activate', ability, null)
    return
  }
  if (props.opponents.length === 1) {
    emit('activate', ability, props.opponents[0].id)
    return
  }
  choosing.value = ability
}

function target(opponent: BattleOpponent): void {
  if (choosing.value) emit('activate', choosing.value, opponent.id)
  choosing.value = null
}

function hint(ability: BattleAbilityInfo): string {
  const left = props.cooldownLeft(ability)
  if (left > 0) return `Disponible en ${left} preguntas`
  if (props.energy < ability.cost) return `Faltan ${ability.cost - props.energy} de energía`
  return `${ability.cost} de energía`
}
</script>

<template>
  <section class="rounded-[0.75rem] border-[1px] border-slate-500/40 bg-slate-900/60 p-3 space-y-3" aria-label="Habilidades de batalla">
    <div>
      <div class="flex items-center justify-between text-xs font-bold text-slate-200">
        <span>⚡ Energía</span>
        <span>{{ energy }} / {{ maxEnergy }}</span>
      </div>
      <div
        class="mt-1 h-2 w-full overflow-hidden rounded-full bg-slate-700"
        role="progressbar"
        :aria-valuenow="energy"
        aria-valuemin="0"
        :aria-valuemax="maxEnergy"
      >
        <div class="h-full rounded-full bg-amber-400 motion-reduce:transition-none transition-all duration-500" :style="{ width: `${percent}%` }" />
      </div>
    </div>

    <ul v-if="effectLabels.length" class="flex flex-wrap gap-2">
      <li v-for="label in effectLabels" :key="label" class="rounded-full bg-indigo-500/20 px-2 py-0.5 text-[11px] font-semibold text-indigo-200">
        {{ label }}
      </li>
    </ul>

    <div class="grid grid-cols-3 gap-2">
      <button
        v-for="ability in abilities"
        :key="ability.key"
        type="button"
        class="min-h-[3.25rem] rounded-[0.5rem] border-[1px] border-slate-500/40 px-1 py-1 text-center text-xs font-bold transition disabled:cursor-not-allowed disabled:opacity-40"
        :class="ability.is_attack ? 'bg-rose-600/30 enabled:hover:bg-rose-600/50' : 'bg-emerald-600/30 enabled:hover:bg-emerald-600/50'"
        :disabled="!canUse(ability) || pending !== null"
        :title="hint(ability)"
        @click="pick(ability)"
      >
        <span class="block">{{ ability.label }}</span>
        <span class="block text-[10px] font-normal text-slate-300">{{ hint(ability) }}</span>
      </button>
    </div>

    <div
      v-if="choosing"
      class="space-y-2"
      role="group"
      :aria-label="`Elegir objetivo de ${choosing.label}`"
    >
      <p class="text-xs font-bold text-slate-200">
        ¿A quién apuntas con {{ choosing.label }}?
      </p>
      <div class="flex max-h-32 flex-wrap gap-2 overflow-y-auto">
        <button
          v-for="opponent in opponents"
          :key="opponent.id"
          type="button"
          class="rounded-full bg-slate-700 px-3 py-1 text-xs font-semibold hover:bg-slate-600"
          @click="target(opponent)"
        >
          {{ opponent.name }}
        </button>
        <button type="button" class="rounded-full px-3 py-1 text-xs text-slate-400 hover:text-slate-200" @click="choosing = null">
          Cancelar
        </button>
      </div>
    </div>

    <ul v-if="announcements.length" class="space-y-1 text-[11px] text-slate-300" aria-live="polite">
      <li v-for="line in announcements" :key="line">
        ⚔️ {{ line }}
      </li>
    </ul>

    <p
      v-if="message"
      class="text-xs font-semibold"
      :class="message.tone === 'success' ? 'text-emerald-300' : 'text-rose-300'"
      role="status"
    >
      {{ message.text }}
    </p>
  </section>
</template>
