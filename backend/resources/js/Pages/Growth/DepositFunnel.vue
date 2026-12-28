<script setup lang="ts">
import PageHeader from '@js/Components/Common/PageHeader/PageHeader.vue'
import { crumbs } from '@js/Components/Common/Breadcrumb/breadcrumbs'
/** Embudo de depósitos: órdenes creadas → detectadas → acreditadas, y tiempo hasta el primer depósito. */
import { computed, onMounted, ref } from 'vue'
import { useDepositFunnel } from '@js/composables/growth/useDepositFunnel'

defineProps<{ title?: string }>()

const iso = (d: Date): string => d.toISOString().slice(0, 10)
const from = ref(iso(new Date(Date.now() - 29 * 86400000)))
const to = ref(iso(new Date()))
const invalidRange = computed(() => !!from.value && !!to.value && from.value > to.value)

const { funnel, loading, error, load } = useDepositFunnel()
const reload = (): Promise<void> => (invalidRange.value ? Promise.resolve() : load(from.value, to.value))
const money = (n: number): string => `$${n.toFixed(2)}`

onMounted(reload)
</script>

<template>
  <div class="container-fluid">
    <PageHeader
      icon="fa-filter"
      title="Embudo de depósitos"
      :breadcrumb-items="crumbs('Crecimiento', 'Embudo de depósitos')"
    />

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
    <template v-else-if="funnel">
      <div class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            Del registro al primer depósito
          </h5>
        </div>
        <div class="card-body row text-center">
          <div class="col-6 col-md-3">
            <h4>{{ funnel.first_deposit.registered }}</h4><p class="mb-0">
              Registrados
            </p>
          </div>
          <div class="col-6 col-md-3">
            <h4>{{ funnel.first_deposit.verified }}</h4><p class="mb-0">
              Con correo verificado
            </p>
          </div>
          <div class="col-6 col-md-3">
            <h4 class="text-success">
              {{ funnel.first_deposit.deposited }}
            </h4><p class="mb-0">
              Depositaron ({{ funnel.first_deposit.conversion_pct }}%)
            </p>
          </div>
          <div class="col-6 col-md-3">
            <h4>{{ funnel.first_deposit.avg_hours }} h</h4><p class="mb-0">
              Promedio hasta el primer depósito
            </p>
          </div>
          <div class="col-12 mt-2 small text-muted">
            En las primeras 24 h: {{ funnel.first_deposit.within_day }} · en la primera semana: {{ funnel.first_deposit.within_week }}
          </div>
        </div>
      </div>

      <div class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            Depósitos USDT a la billetera
          </h5>
        </div>
        <div class="card-body row text-center">
          <div class="col-6 col-md-2">
            <h5>{{ funnel.wallet_deposits.created }}</h5><p class="mb-0 small">
              Creadas
            </p>
          </div>
          <div class="col-6 col-md-2">
            <h5>{{ funnel.wallet_deposits.detected }}</h5><p class="mb-0 small">
              Detectadas en la red
            </p>
          </div>
          <div class="col-6 col-md-2">
            <h5 class="text-success">
              {{ funnel.wallet_deposits.credited }}
            </h5><p class="mb-0 small">
              Acreditadas ({{ funnel.wallet_deposits.conversion_pct }}%)
            </p>
          </div>
          <div class="col-6 col-md-2">
            <h5 class="text-warning">
              {{ funnel.wallet_deposits.expired }}
            </h5><p class="mb-0 small">
              Expiradas
            </p>
          </div>
          <div class="col-6 col-md-2">
            <h5>{{ funnel.wallet_deposits.manual_review }} / {{ funnel.wallet_deposits.rejected }}</h5><p class="mb-0 small">
              Revisión / rechazadas
            </p>
          </div>
          <div class="col-6 col-md-2">
            <h5>{{ money(funnel.wallet_deposits.amount_usd) }}</h5><p class="mb-0 small">
              Acreditado ({{ funnel.wallet_deposits.avg_minutes_to_credit }} min prom.)
            </p>
          </div>
        </div>
      </div>

      <div class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            Compras de productos con USDT
          </h5>
        </div>
        <div class="card-body row text-center">
          <div class="col-6 col-md-2">
            <h5>{{ funnel.product_orders.created }}</h5><p class="mb-0 small">
              Creadas
            </p>
          </div>
          <div class="col-6 col-md-2">
            <h5>{{ funnel.product_orders.detected }}</h5><p class="mb-0 small">
              Detectadas
            </p>
          </div>
          <div class="col-6 col-md-2">
            <h5>{{ funnel.product_orders.confirmed }}</h5><p class="mb-0 small">
              Confirmadas
            </p>
          </div>
          <div class="col-6 col-md-2">
            <h5 class="text-success">
              {{ funnel.product_orders.credited }}
            </h5><p class="mb-0 small">
              Entregadas ({{ funnel.product_orders.conversion_pct }}%)
            </p>
          </div>
          <div class="col-6 col-md-2">
            <h5>{{ funnel.product_orders.expired }} / {{ funnel.product_orders.failed }}</h5><p class="mb-0 small">
              Expiradas / falladas
            </p>
          </div>
          <div class="col-6 col-md-2">
            <h5>{{ funnel.product_orders.mismatched }}</h5><p class="mb-0 small">
              Monto distinto
            </p>
          </div>
        </div>
      </div>

      <div v-if="funnel.wallet_deposits.by_day.length" class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            Por día (billetera)
          </h5>
        </div>
        <div class="table-responsive">
          <table class="table table-sm mb-0">
            <thead>
              <tr>
                <th>Día</th><th class="text-end">
                  Creadas
                </th><th class="text-end">
                  Acreditadas
                </th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="d in funnel.wallet_deposits.by_day" :key="d.day">
                <td>{{ d.day }}</td>
                <td class="text-end">
                  {{ d.created }}
                </td>
                <td class="text-end">
                  {{ d.credited }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </template>
  </div>
</template>
