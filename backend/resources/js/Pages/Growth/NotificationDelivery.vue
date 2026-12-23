<script setup lang="ts">
/** Notificaciones: enviadas, leídas y tiempo hasta la lectura, por tipo. */
import { computed, onMounted, ref } from 'vue'
import { useNotificationStats } from '@js/composables/growth/useNotificationStats'

defineProps<{ title?: string }>()

const iso = (d: Date): string => d.toISOString().slice(0, 10)
const from = ref(iso(new Date(Date.now() - 29 * 86400000)))
const to = ref(iso(new Date()))
const invalidRange = computed(() => !!from.value && !!to.value && from.value > to.value)

const { data, loading, error, load } = useNotificationStats()
const reload = (): Promise<void> => (invalidRange.value ? Promise.resolve() : load(from.value, to.value))
const pct = (n: number | null): string => (n === null ? '—' : `${n}%`)
const mins = (n: number | null): string => (n === null ? '—' : n >= 120 ? `${(n / 60).toFixed(1)} h` : `${n} min`)

onMounted(reload)
</script>

<template>
  <div class="container-fluid">
    <h4 class="mb-3">
      Notificaciones
    </h4>

    <div class="row g-2 align-items-end mb-3">
      <div class="col-6 col-md-3">
        <label class="form-label small mb-0">Desde</label>
        <input v-model="from" type="date" class="form-control">
      </div>
      <div class="col-6 col-md-3">
        <label class="form-label small mb-0">Hasta</label>
        <input v-model="to" type="date" class="form-control">
      </div>
      <div class="col-12 col-md-2">
        <button
          type="button"
          class="btn btn-primary w-100"
          :disabled="loading || invalidRange"
          @click="reload"
        >
          Actualizar
        </button>
      </div>
    </div>

    <div v-if="loading" class="text-muted">
      Cargando…
    </div>
    <div v-else-if="error" class="alert alert-warning">
      {{ error }}
    </div>
    <template v-else-if="data">
      <div class="card mb-3">
        <div class="card-body row text-center">
          <div class="col-6 col-md-3">
            <h4>{{ data.totals.sent }}</h4><p class="mb-0 small">
              Enviadas
            </p>
          </div>
          <div class="col-6 col-md-3">
            <h4 class="text-success">
              {{ data.totals.read }}
            </h4><p class="mb-0 small">
              Leídas ({{ pct(data.totals.read_pct) }})
            </p>
          </div>
          <div class="col-6 col-md-3">
            <h4>{{ data.totals.unread }}</h4><p class="mb-0 small">
              Sin leer
            </p>
          </div>
          <div class="col-6 col-md-3">
            <h4>{{ mins(data.totals.avg_minutes_to_read) }}</h4><p class="mb-0 small">
              Tiempo medio hasta leerla
            </p>
          </div>
        </div>
      </div>
      <p class="text-muted small">
        Las notificaciones se purgan a los 30 días; este resumen se conserva.
        <template v-if="data.first_day">
          Datos desde {{ data.first_day }}.
        </template>
      </p>

      <div class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            Por tipo
          </h5>
        </div>
        <div class="table-responsive">
          <table class="table table-sm mb-0">
            <thead>
              <tr>
                <th>Tipo</th><th class="text-end">
                  Enviadas
                </th><th class="text-end">
                  Leídas
                </th><th class="text-end">
                  % leídas
                </th><th class="text-end">
                  Tiempo medio
                </th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="r in data.by_type" :key="r.type">
                <td>{{ r.type }}</td>
                <td class="text-end">
                  {{ r.sent }}
                </td>
                <td class="text-end">
                  {{ r.read }}
                </td>
                <td class="text-end">
                  {{ pct(r.read_pct) }}
                </td>
                <td class="text-end">
                  {{ mins(r.avg_minutes_to_read) }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </template>
  </div>
</template>
