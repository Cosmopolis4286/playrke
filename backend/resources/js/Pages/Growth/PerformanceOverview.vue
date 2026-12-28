<script setup lang="ts">
/** Caché y rendimiento: aciertos de caché (muestreados), reservas servidas, fallos externos y memoria de Redis. */
import { onMounted } from 'vue'
import { usePerformanceOverview } from '@js/composables/growth/usePerformanceOverview'
import type { RedisMemory } from '@js/types/growth/growth'

defineProps<{ title?: string }>()

const { data, loading, error, load } = usePerformanceOverview()
onMounted(load)

function memoryText(m: RedisMemory | null): string {
  if (!m) return 'sin datos'
  const max = m.max_mb ? ` de ${m.max_mb} MB (${m.percent}%)` : ' (sin tope)'
  return `${m.used_mb} MB${max} · ${m.keys ?? 0} claves`
}
</script>

<template>
  <div class="container-fluid">
    <h4 class="mb-3">
      Caché y rendimiento
    </h4>

    <div v-if="loading" class="text-muted">
      Cargando…
    </div>
    <div v-else-if="error" class="alert alert-warning">
      {{ error }}
    </div>
    <template v-else-if="data">
      <p class="small text-muted">
        Aciertos y fallos muestreados (1 de cada {{ data.config.sample_every }}) · insignias del menú en caché {{ data.config.badge_seconds }} s ·
        tras un fallo externo no se reintenta durante {{ data.config.fail_backoff_seconds }} s ·
        Redis de caché {{ data.config.separate_cache_instance ? 'separado' : 'compartido con colas y sesiones' }}.
      </p>

      <div class="row text-center mb-3">
        <div class="col-6 col-md-3">
          <h4>{{ data.totals.hit_rate === null ? '—' : `${data.totals.hit_rate}%` }}</h4><p class="mb-0 small">
            Aciertos de caché
          </p>
        </div>
        <div class="col-6 col-md-3">
          <h4>{{ data.totals.stale_served }}</h4><p class="mb-0 small">
            Valores de reserva servidos
          </p>
        </div>
        <div class="col-6 col-md-3">
          <h4 :class="data.totals.external_failures > 0 ? 'text-warning' : ''">
            {{ data.totals.external_failures }}
          </h4><p class="mb-0 small">
            Fallos de fuentes externas
          </p>
        </div>
        <div class="col-6 col-md-3">
          <h4>{{ data.totals.hits + data.totals.misses }}</h4><p class="mb-0 small">
            Lecturas de caché (estimadas)
          </p>
        </div>
      </div>

      <ul class="list-unstyled small">
        <li>
          Redis principal (colas, sesiones):
          <strong :class="(data.redis.default?.percent ?? 0) >= data.config.warn_percent ? 'text-danger' : ''">{{ memoryText(data.redis.default) }}</strong>
        </li>
        <li>
          Redis de caché:
          <strong :class="(data.redis.cache?.percent ?? 0) >= data.config.warn_percent ? 'text-danger' : ''">{{ memoryText(data.redis.cache) }}</strong>
        </li>
      </ul>

      <table class="table table-sm">
        <thead>
          <tr>
            <th>Día</th><th class="text-end">
              % aciertos
            </th><th class="text-end">
              Reserva servida
            </th><th class="text-end">
              Fallos externos
            </th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="d in data.by_day" :key="d.date">
            <td>{{ d.date }}</td>
            <td class="text-end">
              {{ d.hit_rate === null ? '—' : `${d.hit_rate}%` }}
            </td>
            <td class="text-end">
              {{ d.stale_served }}
            </td>
            <td class="text-end">
              {{ d.external_failures }}
            </td>
          </tr>
        </tbody>
      </table>
    </template>
  </div>
</template>
