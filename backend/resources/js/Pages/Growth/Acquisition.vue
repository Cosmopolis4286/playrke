<script setup lang="ts">
import PageHeader from '@js/Components/Common/PageHeader/PageHeader.vue'
import { crumbs } from '@js/Components/Common/Breadcrumb/breadcrumbs'
/**
 * Adquisición: registros, verificados y depositantes por canal, campaña, dispositivo y país,
 * contra el gasto cargado (costo por registro y por depositante).
 */
import { computed, onMounted, reactive, ref } from 'vue'
import { useAcquisition } from '@js/composables/growth/useAcquisition'
import type { AcquisitionRow } from '@js/types/growth/growth'

defineProps<{ title?: string }>()

const iso = (d: Date): string => d.toISOString().slice(0, 10)
const from = ref(iso(new Date(Date.now() - 29 * 86400000)))
const to = ref(iso(new Date()))
const invalidRange = computed(() => !!from.value && !!to.value && from.value > to.value)

const { overview, costs, loading, error, load, addCost, removeCost } = useAcquisition()
const form = reactive({ source: '', campaign: '', spent_on: iso(new Date()), amount_usd: '' })

const money = (n: number | null | undefined): string => (n == null ? '—' : `$${n.toFixed(2)}`)
const reload = (): Promise<void> => (invalidRange.value ? Promise.resolve() : load(from.value, to.value))

async function submitCost(): Promise<void> {
  const amount = Number(form.amount_usd)
  if (!form.source.trim() || !(amount > 0)) return
  const ok = await addCost({
    source: form.source.trim(),
    campaign: form.campaign.trim() || undefined,
    spent_on: form.spent_on,
    amount_usd: amount
  })
  if (ok) {
    form.amount_usd = ''
    form.campaign = ''
    await reload()
  }
}

async function dropCost(id: string): Promise<void> {
  if (await removeCost(id)) await reload()
}

onMounted(reload)

const groups: { label: string; rows: () => AcquisitionRow[] }[] = [
  { label: 'Dispositivo', rows: () => overview.value?.by_device ?? [] },
  { label: 'País', rows: () => overview.value?.by_country ?? [] }
]
</script>

<template>
  <div class="container-fluid">
    <PageHeader
      icon="fa-bullseye"
      title="Adquisición"
      :breadcrumb-items="crumbs('Crecimiento', 'Adquisición')"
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
    <template v-else-if="overview">
      <div class="card mb-3">
        <div class="card-body">
          <div class="row text-center">
            <div class="col-6 col-md-3">
              <h4>{{ overview.totals.registrations }}</h4><p class="mb-0">
                Registros
              </p>
            </div>
            <div class="col-6 col-md-3">
              <h4 class="text-success">
                {{ overview.totals.depositors }}
              </h4><p class="mb-0">
                Con depósito ({{ overview.totals.conversion_pct }}%)
              </p>
            </div>
            <div class="col-6 col-md-3">
              <h4>{{ money(overview.totals.spend) }}</h4><p class="mb-0">
                Gasto cargado
              </p>
            </div>
            <div class="col-6 col-md-3">
              <h4 class="text-muted">
                {{ overview.totals.untracked }}
              </h4><p class="mb-0">
                Sin origen registrado
              </p>
            </div>
          </div>
        </div>
      </div>

      <div class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            Por canal
          </h5>
        </div>
        <div class="table-responsive">
          <table class="table table-sm mb-0">
            <thead>
              <tr>
                <th>Canal</th><th class="text-end">
                  Registros
                </th><th class="text-end">
                  Verificados
                </th><th class="text-end">
                  Depositantes
                </th>
                <th class="text-end">
                  Conv.
                </th><th class="text-end">
                  Depósitos
                </th><th class="text-end">
                  Gasto
                </th>
                <th class="text-end">
                  Costo/registro
                </th><th class="text-end">
                  Costo/depositante
                </th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="r in overview.by_source" :key="r.key">
                <td>{{ r.key }}</td>
                <td class="text-end">
                  {{ r.registrations }}
                </td>
                <td class="text-end">
                  {{ r.verified }}
                </td>
                <td class="text-end">
                  {{ r.depositors }}
                </td>
                <td class="text-end">
                  {{ r.conversion_pct }}%
                </td>
                <td class="text-end">
                  {{ money(r.deposits_usd) }}
                </td>
                <td class="text-end">
                  {{ money(r.spend) }}
                </td>
                <td class="text-end">
                  {{ money(r.cost_per_registration) }}
                </td>
                <td class="text-end">
                  {{ money(r.cost_per_depositor) }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <div v-if="overview.by_campaign.length" class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            Por campaña
          </h5>
        </div>
        <div class="table-responsive">
          <table class="table table-sm mb-0">
            <thead>
              <tr>
                <th>Canal</th><th>Campaña</th><th class="text-end">
                  Registros
                </th><th class="text-end">
                  Depositantes
                </th>
                <th class="text-end">
                  Conv.
                </th><th class="text-end">
                  Depósitos
                </th><th class="text-end">
                  Gasto
                </th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="r in overview.by_campaign" :key="r.key">
                <td>{{ r.source }}</td><td>{{ r.campaign }}</td>
                <td class="text-end">
                  {{ r.registrations }}
                </td>
                <td class="text-end">
                  {{ r.depositors }}
                </td>
                <td class="text-end">
                  {{ r.conversion_pct }}%
                </td>
                <td class="text-end">
                  {{ money(r.deposits_usd) }}
                </td>
                <td class="text-end">
                  {{ money(r.spend) }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <div class="row">
        <div v-for="g in groups" :key="g.label" class="col-12 col-md-6">
          <div class="card mb-3">
            <div class="card-header">
              <h5 class="card-title mb-0">
                Por {{ g.label.toLowerCase() }}
              </h5>
            </div>
            <div class="table-responsive">
              <table class="table table-sm mb-0">
                <thead>
                  <tr>
                    <th>{{ g.label }}</th><th class="text-end">
                      Registros
                    </th><th class="text-end">
                      Depositantes
                    </th><th class="text-end">
                      Conv.
                    </th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="r in g.rows()" :key="r.key">
                    <td>{{ r.key }}</td>
                    <td class="text-end">
                      {{ r.registrations }}
                    </td>
                    <td class="text-end">
                      {{ r.depositors }}
                    </td>
                    <td class="text-end">
                      {{ r.conversion_pct }}%
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </div>
    </template>

    <div class="card mb-3">
      <div class="card-header">
        <h5 class="card-title mb-0">
          Gasto de marketing
        </h5>
      </div>
      <div class="card-body">
        <form class="row g-2 mb-3" @submit.prevent="submitCost">
          <div class="col-6 col-md-3">
            <input v-model="form.source" class="form-control" placeholder="Canal (igual a utm_source)">
          </div>
          <div class="col-6 col-md-3">
            <input v-model="form.campaign" class="form-control" placeholder="Campaña (opcional)">
          </div>
          <div class="col-6 col-md-2">
            <input v-model="form.spent_on" type="date" class="form-control">
          </div>
          <div class="col-6 col-md-2">
            <input
              v-model="form.amount_usd"
              type="number"
              min="0.01"
              step="0.01"
              class="form-control"
              placeholder="USD"
            >
          </div>
          <div class="col-12 col-md-2">
            <button type="submit" class="btn btn-outline-primary w-100">
              Agregar
            </button>
          </div>
        </form>
        <p v-if="!costs.length" class="text-muted small mb-0">
          Sin gasto cargado en el rango.
        </p>
        <table v-else class="table table-sm mb-0">
          <tbody>
            <tr v-for="c in costs" :key="c.id">
              <td>{{ c.spent_on }}</td><td>{{ c.source }}</td><td>{{ c.campaign ?? '—' }}</td>
              <td class="text-end">
                {{ money(c.amount_usd) }}
              </td>
              <td class="text-end">
                <button type="button" class="btn btn-sm btn-link text-danger" @click="dropCost(c.id)">
                  Quitar
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</template>
