<script setup lang="ts">
/** Búsqueda y filtros: búsquedas lentas, bloqueos por frecuencia, per_page topados y filtros descartados (14 días). */
import { onMounted } from 'vue'
import { useSearchOverview } from '@js/composables/growth/useSearchOverview'

defineProps<{ title?: string }>()

const { data, loading, error, load } = useSearchOverview()
onMounted(load)
</script>

<template>
  <div class="container-fluid">
    <h4 class="mb-3">
      Búsquedas y filtros
    </h4>

    <div v-if="loading" class="text-muted">
      Cargando…
    </div>
    <div v-else-if="error" class="alert alert-warning">
      {{ error }}
    </div>
    <template v-else-if="data">
      <p class="small text-muted">
        Modo de búsqueda: <strong>{{ data.config.mode }}</strong> · término de {{ data.config.min_length }} a {{ data.config.max_length }} caracteres ·
        hasta {{ data.config.max_per_page }} filas por página · {{ data.config.per_minute }} búsquedas/min por persona ·
        «lenta» a partir de {{ data.config.slow_ms }} ms.
      </p>

      <div class="row text-center mb-3">
        <div class="col-6 col-md-3">
          <h4 :class="data.totals.slow > 0 ? 'text-warning' : ''">
            {{ data.totals.slow }}
          </h4><p class="mb-0 small">
            Búsquedas lentas
          </p>
        </div>
        <div class="col-6 col-md-3">
          <h4>{{ data.totals.throttled }}</h4><p class="mb-0 small">
            Bloqueadas por frecuencia
          </p>
        </div>
        <div class="col-6 col-md-3">
          <h4>{{ data.totals.per_page_clamped }}</h4><p class="mb-0 small">
            Páginas topadas
          </p>
        </div>
        <div class="col-6 col-md-3">
          <h4>{{ data.totals.filters_dropped }}</h4><p class="mb-0 small">
            Filtros inválidos descartados
          </p>
        </div>
      </div>

      <table class="table table-sm">
        <thead>
          <tr>
            <th>Día</th><th class="text-end">
              Lentas
            </th><th class="text-end">
              Bloqueadas
            </th><th class="text-end">
              Topadas
            </th><th class="text-end">
              Descartados
            </th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="d in data.by_day" :key="d.date">
            <td>{{ d.date }}</td>
            <td class="text-end">
              {{ d.slow }}
            </td>
            <td class="text-end">
              {{ d.throttled }}
            </td>
            <td class="text-end">
              {{ d.per_page_clamped }}
            </td>
            <td class="text-end">
              {{ d.filters_dropped }}
            </td>
          </tr>
        </tbody>
      </table>
    </template>
  </div>
</template>
