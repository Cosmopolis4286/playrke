<script setup lang="ts">
/** Sorteos en vivo: retraso real de inicio por día y capacidad de workers frente a salas en curso y próximas. */
import { onMounted } from 'vue'
import { useBingoLiveOps } from '@js/composables/growth/useBingoLiveOps'

defineProps<{ title?: string }>()

const { data, loading, error, load } = useBingoLiveOps()
onMounted(load)
</script>

<template>
  <div class="container-fluid">
    <h4 class="mb-3">
      Sorteos en vivo
    </h4>

    <div v-if="loading" class="text-muted">
      Cargando…
    </div>
    <div v-else-if="error" class="alert alert-warning">
      {{ error }}
    </div>
    <template v-else-if="data">
      <div v-if="data.now.at_risk" class="alert alert-danger">
        Hay más salas en curso o por empezar ({{ data.now.live_rooms + data.now.starting_in_15_min }}) que workers de sorteo
        ({{ data.now.draw_workers }}): alguna sala puede empezar tarde. Sube <code>BINGO_DRAW_WORKERS</code>.
      </div>

      <div class="row text-center mb-3">
        <div class="col-4">
          <h4>{{ data.now.live_rooms }}</h4><p class="mb-0 small">
            Salas en curso
          </p>
        </div>
        <div class="col-4">
          <h4>{{ data.now.starting_in_15_min }}</h4><p class="mb-0 small">
            Empiezan en 15 min
          </p>
        </div>
        <div class="col-4">
          <h4>{{ data.now.draw_workers }}</h4><p class="mb-0 small">
            Workers de sorteo · modo {{ data.now.draw_mode === 'stepped' ? 'por pasos' : 'un worker por sala' }}
          </p>
        </div>
      </div>

      <p class="small text-muted">
        Se registra un error en el log cuando una sala empieza con más de {{ data.alert_after_seconds }} s de retraso.
      </p>

      <table class="table table-sm">
        <thead>
          <tr>
            <th>Día</th><th class="text-end">
              Inicios
            </th><th class="text-end">
              Retraso medio (s)
            </th><th class="text-end">
              Máximo (s)
            </th><th class="text-end">
              &gt; 15 s
            </th><th class="text-end">
              &gt; 60 s
            </th><th class="text-end" title="Ventas del punto de venta reintentadas que se respondieron sin duplicar">
              Ventas repetidas evitadas
            </th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="d in data.by_day" :key="d.date">
            <td>{{ d.date }}</td>
            <td class="text-end">
              {{ d.starts }}
            </td>
            <td class="text-end">
              {{ d.avg_delay_seconds ?? '—' }}
            </td>
            <td class="text-end">
              {{ d.max_delay_seconds }}
            </td>
            <td class="text-end">
              {{ d.over_15s }}
            </td>
            <td class="text-end">
              {{ d.over_60s }}
            </td>
            <td class="text-end">
              {{ d.sale_replays }}
            </td>
          </tr>
        </tbody>
      </table>
    </template>
  </div>
</template>
