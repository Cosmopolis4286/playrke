<script setup lang="ts">
/** Exportaciones (últimos 30 días): por tipo, por persona y registro de las últimas. Sin datos exportados. */
import { onMounted } from 'vue'
import { useExportsOverview } from '@js/composables/growth/useExportsOverview'

defineProps<{ title?: string }>()

const { data, loading, error, load } = useExportsOverview()
onMounted(load)

const STATUS: Record<string, string> = {
  completed: 'Completa',
  truncated: 'Cortada por límite',
  failed: 'Fallida',
  queued: 'En cola',
  running: 'Generando'
}
</script>

<template>
  <div class="container-fluid">
    <h4 class="mb-3">
      Exportaciones
    </h4>

    <div v-if="loading" class="text-muted">
      Cargando…
    </div>
    <div v-else-if="error" class="alert alert-warning">
      {{ error }}
    </div>
    <template v-else-if="data">
      <p class="small text-muted">
        Límite: {{ data.limits.per_minute }}/min y {{ data.limits.per_hour }}/h por persona; hasta {{ data.limits.max_rows }} filas por archivo;
        por encima de {{ data.limits.sync_max_rows }} filas los movimientos de billetera se generan en cola.
        Bloqueadas por frecuencia (7 días): {{ data.throttled_by_day.reduce((a, d) => a + d.blocked, 0) }}.
      </p>

      <div class="row">
        <div class="col-lg-7">
          <h6>Por tipo (30 días)</h6>
          <table class="table table-sm">
            <thead>
              <tr>
                <th>Tipo</th><th class="text-end">
                  Exports
                </th><th class="text-end">
                  Filas
                </th><th class="text-end">
                  Medio (ms)
                </th><th class="text-end">
                  Máx (ms)
                </th><th class="text-end">
                  Cortados
                </th><th class="text-end">
                  Fallidos
                </th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="t in data.by_type" :key="t.type + t.format">
                <td>{{ t.type }} <span class="text-muted small">{{ t.format }}</span></td>
                <td class="text-end">
                  {{ t.exports }}
                </td>
                <td class="text-end">
                  {{ t.rows }}
                </td>
                <td class="text-end">
                  {{ t.avg_ms }}
                </td>
                <td class="text-end">
                  {{ t.max_ms }}
                </td>
                <td class="text-end">
                  {{ t.truncated }}
                </td>
                <td class="text-end" :class="t.failed > 0 ? 'text-danger' : ''">
                  {{ t.failed }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <div class="col-lg-5">
          <h6>Quién más exporta (30 días)</h6>
          <table class="table table-sm">
            <tbody>
              <tr v-for="u in data.by_user" :key="u.username">
                <td>{{ u.username }}</td><td class="text-end">
                  {{ u.exports }} exports
                </td><td class="text-end">
                  {{ u.rows }} filas
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <h6 class="mt-3">
        Últimas exportaciones
      </h6>
      <table class="table table-sm">
        <thead>
          <tr>
            <th>Fecha</th><th>Persona</th><th>Tipo</th><th>Estado</th><th class="text-end">
              Filas
            </th><th class="text-end">
              ms
            </th><th>Filtros usados</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="(r, i) in data.recent" :key="i">
            <td>{{ r.at?.replace('T', ' ').slice(0, 19) }}</td>
            <td>{{ r.username ?? '—' }}</td>
            <td>{{ r.type }}</td>
            <td>{{ STATUS[r.status] ?? r.status }}</td>
            <td class="text-end">
              {{ r.rows }}
            </td>
            <td class="text-end">
              {{ r.duration_ms }}
            </td>
            <td class="small text-muted">
              {{ r.filters.join(', ') || '—' }}
            </td>
          </tr>
        </tbody>
      </table>
    </template>
  </div>
</template>
