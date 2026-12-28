<script setup lang="ts">
import PageHeader from '@js/Components/Common/PageHeader/PageHeader.vue'
import { crumbs } from '@js/Components/Common/Breadcrumb/breadcrumbs'
/** Retención por cohorte semanal de registro (D1, D7, D30) y actividad diaria/semanal/mensual. */
import { computed, onMounted, ref } from 'vue'
import { useRetention } from '@js/composables/growth/useRetention'
import type { RetentionPoint } from '@js/types/growth/growth'

defineProps<{ title?: string }>()

const iso = (d: Date): string => d.toISOString().slice(0, 10)
const from = ref(iso(new Date(Date.now() - 89 * 86400000)))
const to = ref(iso(new Date()))
const invalidRange = computed(() => !!from.value && !!to.value && from.value > to.value)

const { data, loading, error, load } = useRetention()
const reload = (): Promise<void> => (invalidRange.value ? Promise.resolve() : load(from.value, to.value))
const pct = (n: number | null): string => (n === null ? '—' : `${n}%`)
const cell = (p: RetentionPoint): string => (p.pct === null ? '—' : `${p.pct}% (${p.retained}/${p.eligible})`)

onMounted(reload)
</script>

<template>
  <div class="container-fluid">
    <PageHeader
      icon="fa-redo"
      title="Retención"
      :breadcrumb-items="crumbs('Crecimiento', 'Retención')"
    />

    <div class="row g-2 align-items-end mb-3">
      <div class="col-6 col-md-3">
        <label class="form-label small mb-0">Registrados desde</label>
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
          <div class="col-6 col-md-2">
            <h4>{{ pct(data.totals.d1) }}</h4><p class="mb-0 small">
              Retención D1
            </p>
          </div>
          <div class="col-6 col-md-2">
            <h4>{{ pct(data.totals.d7) }}</h4><p class="mb-0 small">
              Retención D7
            </p>
          </div>
          <div class="col-6 col-md-2">
            <h4>{{ pct(data.totals.d30) }}</h4><p class="mb-0 small">
              Retención D30
            </p>
          </div>
          <div class="col-6 col-md-2">
            <h4>{{ data.activity.dau }}</h4><p class="mb-0 small">
              Activos hoy/ayer (DAU)
            </p>
          </div>
          <div class="col-6 col-md-2">
            <h4>{{ data.activity.wau }} / {{ data.activity.mau }}</h4><p class="mb-0 small">
              WAU / MAU
            </p>
          </div>
          <div class="col-6 col-md-2">
            <h4>{{ pct(data.activity.stickiness_pct) }}</h4><p class="mb-0 small">
              DAU/MAU
            </p>
          </div>
        </div>
      </div>

      <p class="text-muted small">
        Retención = usuarios activos exactamente el día N después de registrarse, entre los que ya cumplieron ese día.
        Actividad = login, compra, depósito, retiro o juego.
        <template v-if="data.activity.first_day">
          Datos desde {{ data.activity.first_day }}; los logins solo se cuentan desde que existe el registro de seguridad.
        </template>
      </p>

      <div class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            Cohortes por semana de registro
          </h5>
        </div>
        <div class="table-responsive">
          <table class="table table-sm mb-0">
            <thead>
              <tr>
                <th>Semana</th><th class="text-end">
                  Usuarios
                </th><th class="text-end">
                  D1
                </th><th class="text-end">
                  D7
                </th><th class="text-end">
                  D30
                </th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="c in data.cohorts" :key="c.week_start">
                <td>{{ c.week_start }}</td>
                <td class="text-end">
                  {{ c.size }}
                </td>
                <td class="text-end">
                  {{ cell(c.d1) }}
                </td>
                <td class="text-end">
                  {{ cell(c.d7) }}
                </td>
                <td class="text-end">
                  {{ cell(c.d30) }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <div v-if="data.activity.by_day.length" class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            Usuarios activos por día
          </h5>
        </div>
        <div class="table-responsive" style="max-height: 320px">
          <table class="table table-sm mb-0">
            <tbody>
              <tr v-for="d in [...data.activity.by_day].reverse()" :key="d.day">
                <td>{{ d.day }}</td>
                <td class="text-end">
                  {{ d.users }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </template>
  </div>
</template>
