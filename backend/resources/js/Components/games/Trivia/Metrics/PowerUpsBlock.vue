<script setup lang="ts">
import type { TriviaPowerUpsMetrics } from '@js/types/games/trivia/metrics'

defineProps<{ data: TriviaPowerUpsMetrics | null; error: string | null }>()
const pct = (n: number | null | undefined): string => (n === null || n === undefined ? '—' : `${n}%`)
</script>

<template>
  <div class="card mb-3">
    <div class="card-header">
      <h5 class="card-title mb-0">
        Comodines (power-ups)
      </h5>
    </div>
    <div class="card-body">
      <div v-if="error" class="alert alert-warning mb-0">
        {{ error }}
      </div>
      <template v-else-if="data">
        <p class="small">
          <strong>{{ data.total_uses }}</strong> usos de {{ data.users }} jugadores · {{ pct(data.ticket_pct) }} con ticket pagado ·
          acierto general {{ pct(data.baseline_correct_pct) }}
        </p>
        <table class="table table-sm">
          <thead>
            <tr>
              <th>Comodín</th><th class="text-end">
                Usos
              </th><th class="text-end">
                Gratis
              </th><th class="text-end">
                Ticket
              </th><th class="text-end">
                Acierto al usarlo
              </th><th class="text-end">
                vs. general
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="t in data.by_type" :key="t.type">
              <td>{{ t.label }}</td>
              <td class="text-end">
                {{ t.uses }}
              </td>
              <td class="text-end">
                {{ t.free }}
              </td>
              <td class="text-end">
                {{ t.tickets }}
              </td>
              <td class="text-end">
                {{ pct(t.correct_pct) }}
              </td>
              <td class="text-end">
                {{ t.lift_pts === null ? '—' : `${t.lift_pts > 0 ? '+' : ''}${t.lift_pts} pts` }}
              </td>
            </tr>
          </tbody>
        </table>
        <p class="small mb-1">
          Ganaron premio: <strong>{{ pct(data.players_vs_winners.used.win_pct) }}</strong> de quienes usaron comodines ({{ data.players_vs_winners.used.players }}) vs.
          <strong>{{ pct(data.players_vs_winners.not_used.win_pct) }}</strong> de quienes no ({{ data.players_vs_winners.not_used.players }}).
        </p>
        <p class="text-muted small mb-0">
          {{ data.note }}
        </p>
      </template>
    </div>
  </div>
</template>
