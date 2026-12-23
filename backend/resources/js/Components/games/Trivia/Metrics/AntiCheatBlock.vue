<script setup lang="ts">
import type { TriviaAntiCheatMetrics } from '@js/types/games/trivia/metrics'

defineProps<{ data: TriviaAntiCheatMetrics | null; error: string | null }>()
const pct = (n: number | null | undefined): string => (n === null || n === undefined ? '—' : `${n}%`)
</script>

<template>
  <div class="card mb-3">
    <div class="card-header">
      <h5 class="card-title mb-0">
        Anti-trampa en Trivia
      </h5>
    </div>
    <div class="card-body">
      <div v-if="error" class="alert alert-warning mb-0">
        {{ error }}
      </div>
      <template v-else-if="data">
        <div class="row text-center mb-3">
          <div class="col-6 col-md-3">
            <h4>{{ data.flags.total }}</h4><p class="mb-0 small">
              Señales ({{ data.flags.users }} jugadores)
            </p>
          </div>
          <div class="col-6 col-md-3">
            <h4>{{ data.flags.per_1000_answers ?? '—' }}</h4><p class="mb-0 small">
              Señales por 1000 respuestas
            </p>
          </div>
          <div class="col-6 col-md-3">
            <h4>{{ data.suspensions.created }}</h4><p class="mb-0 small">
              Suspensiones por Trivia ({{ data.suspensions.resolved }} resueltas)
            </p>
          </div>
          <div class="col-6 col-md-3">
            <h4>{{ pct(data.suspensions.false_positive_pct) }}</h4><p class="mb-0 small">
              Falsos positivos
            </p>
          </div>
        </div>
        <table class="table table-sm">
          <thead>
            <tr>
              <th>Señal</th><th class="text-end">
                Señales
              </th><th class="text-end">
                Jugadores
              </th><th class="text-end">
                Suspensiones
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="s in data.flags.by_signal" :key="s.signal">
              <td>{{ s.label }}</td>
              <td class="text-end">
                {{ s.flags }}
              </td>
              <td class="text-end">
                {{ s.users }}
              </td>
              <td class="text-end">
                {{ s.suspensions }}
              </td>
            </tr>
          </tbody>
        </table>
        <p v-if="data.top_games.length" class="small mb-2">
          <strong>Salas con más señales:</strong>
          <span v-for="g in data.top_games" :key="g.game_id" class="badge bg-secondary ms-1">{{ g.room }} ({{ g.flags }})</span>
        </p>
        <h6>Rápidos y casi perfectos</h6>
        <p class="text-muted small">
          Al menos 20 respuestas, promedio bajo {{ data.fast_threshold_ms }} ms y ≥ 90 % de acierto. Es una pista para revisar, no una prueba.
        </p>
        <ul class="small mb-0">
          <li v-for="p in data.fast_accurate_players" :key="p.username">
            {{ p.username }}: {{ p.answers }} respuestas, {{ p.avg_ms }} ms de media, {{ p.correct_pct }}% de acierto
          </li>
          <li v-if="!data.fast_accurate_players.length" class="text-muted">
            Ninguno en el rango.
          </li>
        </ul>
      </template>
    </div>
  </div>
</template>
