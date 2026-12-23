<script setup lang="ts">
import { computed } from 'vue'
import type { TriviaPeakHoursMetrics } from '@js/types/games/trivia/metrics'

const props = defineProps<{ data: TriviaPeakHoursMetrics | null; error: string | null }>()
const pct = (n: number | null | undefined): string => (n === null || n === undefined ? '—' : `${n}%`)
const DAYS = ['Dom', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb']
const max = computed(() => Math.max(1, ...(props.data?.heatmap ?? []).flat()))
/** Intensidad 0-1 de una celda del mapa de calor. */
const alpha = (n: number): number => (n === 0 ? 0 : 0.15 + 0.85 * (n / max.value))
</script>

<template>
  <div class="card mb-3">
    <div class="card-header">
      <h5 class="card-title mb-0">
        Horarios pico
      </h5>
    </div>
    <div class="card-body">
      <div v-if="error" class="alert alert-warning mb-0">
        {{ error }}
      </div>
      <template v-else-if="data">
        <p class="small">
          Hora pico de inscripciones: <strong>{{ data.peak_hour === null ? '—' : `${data.peak_hour}:00` }}</strong> (hora de la aplicación, {{ data.timezone }}).
        </p>
        <div class="table-responsive">
          <table class="table table-sm table-bordered text-center mb-3" style="font-size: 0.7rem">
            <thead>
              <tr>
                <th />
                <th v-for="h in 24" :key="h">
                  {{ h - 1 }}
                </th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="(row, d) in data.heatmap" :key="d">
                <th>{{ DAYS[d] }}</th>
                <td
                  v-for="(n, h) in row"
                  :key="h"
                  :style="{ background: `rgba(13, 110, 253, ${alpha(n)})` }"
                  :title="`${DAYS[d]} ${h}:00 — ${n} inscripciones`"
                >
                  {{ n || '' }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <div class="row">
          <div class="col-md-6">
            <table class="table table-sm">
              <thead>
                <tr>
                  <th>Día</th><th class="text-end">
                    Inscripciones
                  </th><th class="text-end">
                    Partidas
                  </th><th class="text-end">
                    Jugadores
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="d in data.by_weekday" :key="d.dow">
                  <td>{{ d.label }}</td>
                  <td class="text-end">
                    {{ d.registrations }}
                  </td>
                  <td class="text-end">
                    {{ d.games }}
                  </td>
                  <td class="text-end">
                    {{ d.players }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <div class="col-md-6">
            <table class="table table-sm">
              <thead>
                <tr>
                  <th>Hora</th><th class="text-end">
                    Inscripciones
                  </th><th class="text-end">
                    Partidas
                  </th><th class="text-end">
                    Ocupación media
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="h in data.by_hour.filter(x => x.registrations || x.games)" :key="h.hour">
                  <td>{{ h.hour }}:00</td>
                  <td class="text-end">
                    {{ h.registrations }}
                  </td>
                  <td class="text-end">
                    {{ h.games }}
                  </td>
                  <td class="text-end">
                    {{ pct(h.avg_occupancy_pct) }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </template>
    </div>
  </div>
</template>
