<script setup lang="ts">
import type { TriviaRetentionMetrics } from '@js/types/games/trivia/metrics'

defineProps<{ data: TriviaRetentionMetrics | null; error: string | null }>()
const pct = (n: number | null | undefined): string => (n === null || n === undefined ? '—' : `${n}%`)
</script>

<template>
  <div class="card mb-3">
    <div class="card-header">
      <h5 class="card-title mb-0">
        Jugadores nuevos y retención
      </h5>
    </div>
    <div class="card-body">
      <div v-if="error" class="alert alert-warning mb-0">
        {{ error }}
      </div>
      <template v-else-if="data">
        <div class="row text-center mb-3">
          <div class="col-6 col-md-3">
            <h4>{{ data.totals.new_players }}</h4><p class="mb-0 small">
              Jugadores nuevos
            </p>
          </div>
          <div class="col-6 col-md-3">
            <h4>{{ pct(data.totals.paid_first_pct) }}</h4><p class="mb-0 small">
              Pagaron su primera sala
            </p>
          </div>
          <div class="col-6 col-md-3">
            <h4>{{ pct(data.totals.d7.pct) }}</h4><p class="mb-0 small">
              Volvieron en 7 días ({{ data.totals.d7.returned }}/{{ data.totals.d7.eligible }})
            </p>
          </div>
          <div class="col-6 col-md-3">
            <h4>{{ pct(data.totals.d30.pct) }}</h4><p class="mb-0 small">
              Volvieron en 30 días ({{ data.totals.d30.returned }}/{{ data.totals.d30.eligible }})
            </p>
          </div>
        </div>
        <table class="table table-sm">
          <thead>
            <tr>
              <th>Semana (cohorte)</th><th class="text-end">
                Nuevos
              </th><th class="text-end">
                Pagaron
              </th><th class="text-end">
                7 días
              </th><th class="text-end">
                30 días
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="w in data.by_week" :key="w.week">
              <td>{{ w.week }}</td>
              <td class="text-end">
                {{ w.new_players }}
              </td>
              <td class="text-end">
                {{ pct(w.paid_first_pct) }}
              </td>
              <td class="text-end">
                {{ pct(w.d7.pct) }}
              </td>
              <td class="text-end">
                {{ pct(w.d30.pct) }}
              </td>
            </tr>
          </tbody>
        </table>
        <p class="small mb-1">
          Primera sala tras registrarse: el mismo día {{ data.signup_to_first_game.same_day }} · dentro de la semana {{ data.signup_to_first_game.within_week }} · después {{ data.signup_to_first_game.older }}
        </p>
        <p class="text-muted small mb-0">
          {{ data.note }}
        </p>
      </template>
    </div>
  </div>
</template>
