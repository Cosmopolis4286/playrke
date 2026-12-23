<script setup lang="ts">
import { computed } from 'vue'
import type { BattleSummary } from '@js/types/trivia'

const props = defineProps<{ summary: BattleSummary }>()

const stats = computed(() => [
  { label: 'Golpes acertados', value: props.summary.hits_landed },
  { label: 'Golpes bloqueados', value: props.summary.hits_blocked },
  { label: 'Golpes recibidos', value: props.summary.hits_received },
  { label: 'Ataques que frenaste', value: props.summary.hits_shielded },
  { label: 'Energía gastada', value: props.summary.energy_spent },
  { label: 'Energía sobrante', value: props.summary.final_energy }
])
</script>

<template>
  <section class="rounded-[0.75rem] border-[1px] border-slate-500/40 bg-slate-900/60 p-4 space-y-3" aria-label="Resumen de batalla">
    <h2 class="text-sm font-bold text-slate-100">
      ⚡ Tu batalla
    </h2>

    <dl class="grid grid-cols-2 gap-2 sm:grid-cols-3">
      <div v-for="stat in stats" :key="stat.label" class="rounded-[0.5rem] bg-slate-800/70 p-2 text-center">
        <dd class="text-lg font-extrabold text-amber-300">
          {{ stat.value }}
        </dd>
        <dt class="text-[11px] text-slate-300">
          {{ stat.label }}
        </dt>
      </div>
    </dl>

    <p v-if="summary.abilities.length" class="text-xs text-slate-300">
      Habilidades usadas:
      <span v-for="(a, i) in summary.abilities" :key="a.label" class="font-semibold text-slate-100">
        {{ a.label }} ×{{ a.uses }}<template v-if="i < summary.abilities.length - 1">, </template>
      </span>
    </p>
    <p v-else class="text-xs text-slate-400">
      No usaste habilidades en esta partida.
    </p>
  </section>
</template>
