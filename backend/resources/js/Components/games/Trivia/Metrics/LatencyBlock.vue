<script setup lang="ts">
import type { TriviaLatencyGroup, TriviaLatencyMetrics } from '@js/types/games/trivia/metrics'

defineProps<{ data: TriviaLatencyMetrics | null; error: string | null }>()
const pct = (n: number | null | undefined): string => (n === null || n === undefined ? '—' : `${n}%`)
const groups = (d: TriviaLatencyMetrics): { title: string; rows: TriviaLatencyGroup[] }[] => [
  { title: 'Dispositivo', rows: d.by_device },
  { title: 'Conexión', rows: d.by_network }
]
</script>

<template>
  <div class="card mb-3">
    <div class="card-header">
      <h5 class="card-title mb-0">
        Latencia por dispositivo y conexión
      </h5>
    </div>
    <div class="card-body">
      <div v-if="error" class="alert alert-warning mb-0">
        {{ error }}
      </div>
      <template v-else-if="data">
        <p class="small">
          {{ data.answers }} respuestas medidas · conexión conocida en {{ pct(data.network_known_pct) }}
        </p>
        <div v-for="g in groups(data)" :key="g.title" class="mb-3">
          <table class="table table-sm mb-0">
            <thead>
              <tr>
                <th>{{ g.title }}</th><th class="text-end">
                  Respuestas
                </th><th class="text-end">
                  Retraso medio
                </th><th class="text-end">
                  p95
                </th><th class="text-end">
                  Tardías
                </th><th class="text-end">
                  Acierto
                </th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="r in g.rows" :key="r.key">
                <td>{{ r.key }}</td>
                <td class="text-end">
                  {{ r.answers }}
                </td>
                <td class="text-end">
                  {{ r.avg_delay_ms }} ms
                </td>
                <td class="text-end">
                  {{ r.p95_delay_ms }} ms
                </td>
                <td class="text-end" :class="r.late_pct > 10 ? 'text-danger' : ''">
                  {{ pct(r.late_pct) }}
                </td>
                <td class="text-end">
                  {{ pct(r.correct_pct) }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <p class="small mb-1">
          <strong>Tardías según el retraso:</strong>
          <span v-for="b in data.by_delay" :key="b.bucket" class="badge bg-secondary ms-1">{{ b.bucket }} ms: {{ pct(b.late_pct) }} ({{ b.answers }})</span>
        </p>
        <p class="text-muted small mb-0">
          {{ data.note }}
        </p>
      </template>
    </div>
  </div>
</template>
