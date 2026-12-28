<script setup lang="ts">
import PageHeader from '@js/Components/Common/PageHeader/PageHeader.vue'
import { crumbs } from '@js/Components/Common/Breadcrumb/breadcrumbs'
/** Pasivo de billeteras: lo que la plataforma debe a los jugadores, por moneda y por día. */
import { computed, onMounted, ref } from 'vue'
import { useWalletLiability } from '@js/composables/growth/useWalletLiability'

defineProps<{ title?: string }>()

const iso = (d: Date): string => d.toISOString().slice(0, 10)
const from = ref(iso(new Date(Date.now() - 29 * 86400000)))
const to = ref(iso(new Date()))
const invalidRange = computed(() => !!from.value && !!to.value && from.value > to.value)

const { data, loading, error, load } = useWalletLiability()
const reload = (): Promise<void> => (invalidRange.value ? Promise.resolve() : load(from.value, to.value))
const num = (n: number): string => n.toLocaleString('es', { minimumFractionDigits: 2, maximumFractionDigits: 2 })

onMounted(reload)
</script>

<template>
  <div class="container-fluid">
    <PageHeader
      icon="fa-wallet"
      title="Pasivo de billeteras"
      :breadcrumb-items="crumbs('Crecimiento', 'Pasivo de billeteras')"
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
    <p v-else-if="data && !data.series.length" class="text-muted">
      Todavía no hay fotos diarias en el rango. Se generan cada día a las 00:05 UTC.
    </p>
    <template v-else-if="data">
      <div v-for="s in data.series" :key="s.currency" class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            {{ s.currency }}
          </h5>
        </div>
        <div class="card-body">
          <div class="row text-center mb-3">
            <div class="col-6 col-md-3">
              <h4>{{ num(s.latest.balance) }}</h4><p class="mb-0 small">
                Saldo de jugadores ({{ s.latest.date }})
              </p>
            </div>
            <div class="col-6 col-md-3">
              <h4 :class="s.change >= 0 ? 'text-warning' : 'text-success'">
                {{ s.change >= 0 ? '+' : '' }}{{ num(s.change) }}
              </h4><p class="mb-0 small">
                Cambio en el rango<template v-if="s.change_pct !== null">
                  ({{ s.change_pct }}%)
                </template>
              </p>
            </div>
            <div class="col-6 col-md-2">
              <h5>{{ num(s.latest.held) }}</h5><p class="mb-0 small">
                Retenido en holds
              </p>
            </div>
            <div class="col-6 col-md-2">
              <h5>{{ num(s.latest.bonus) }}</h5><p class="mb-0 small">
                Bono
              </p>
            </div>
            <div class="col-6 col-md-2">
              <h5>{{ s.latest.wallets_with_balance }} / {{ s.latest.wallets }}</h5><p class="mb-0 small">
                Billeteras con saldo
              </p>
            </div>
          </div>
          <div class="table-responsive">
            <table class="table table-sm mb-0">
              <thead>
                <tr>
                  <th>Día</th><th class="text-end">
                    Saldo
                  </th><th class="text-end">
                    Bono
                  </th><th class="text-end">
                    Retenido
                  </th><th class="text-end">
                    Con saldo
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="d in [...s.days].reverse()" :key="d.date">
                  <td>{{ d.date }}</td>
                  <td class="text-end">
                    {{ num(d.balance) }}
                  </td>
                  <td class="text-end">
                    {{ num(d.bonus) }}
                  </td>
                  <td class="text-end">
                    {{ num(d.held) }}
                  </td>
                  <td class="text-end">
                    {{ d.wallets_with_balance }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </template>
  </div>
</template>
