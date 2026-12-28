<script setup lang="ts">
import PageHeader from '@js/Components/Common/PageHeader/PageHeader.vue'
import { crumbs } from '@js/Components/Common/Breadcrumb/breadcrumbs'
/** Resultados del marketplace (publicación → venta, disputas, comisiones) y del anti-trampa (señales, suspensiones, falsos positivos). */
import { computed, onMounted, ref } from 'vue'
import { useOutcomes } from '@js/composables/growth/useOutcomes'

defineProps<{ title?: string }>()

const iso = (d: Date): string => d.toISOString().slice(0, 10)
const from = ref(iso(new Date(Date.now() - 29 * 86400000)))
const to = ref(iso(new Date()))
const invalidRange = computed(() => !!from.value && !!to.value && from.value > to.value)

const { marketplace, antiCheat, loading, marketplaceError, antiCheatError, load } = useOutcomes()
const reload = (): Promise<void> => (invalidRange.value ? Promise.resolve() : load(from.value, to.value))
const pct = (n: number | null): string => (n === null ? '—' : `${n}%`)
const hours = (n: number | null): string => (n === null ? '—' : `${n} h`)
const entries = (o: Record<string, number>): [string, number][] => Object.entries(o)

onMounted(reload)
</script>

<template>
  <div class="container-fluid">
    <PageHeader
      icon="fa-store"
      title="Marketplace y anti-trampa"
      :breadcrumb-items="crumbs('Crecimiento', 'Marketplace y anti-trampa')"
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
    <template v-else>
      <div v-if="marketplaceError" class="alert alert-warning">
        {{ marketplaceError }}
      </div>
      <template v-if="marketplace">
        <div class="card mb-3">
          <div class="card-header">
            <h5 class="card-title mb-0">
              Marketplace
            </h5>
          </div>
          <div class="card-body">
            <div class="row text-center mb-3">
              <div class="col-6 col-md-3">
                <h4>{{ marketplace.listings.created }}</h4><p class="mb-0 small">
                  Publicaciones
                </p>
              </div>
              <div class="col-6 col-md-3">
                <h4 class="text-success">
                  {{ pct(marketplace.listings.sold_pct) }}
                </h4><p class="mb-0 small">
                  Vendidas (expiran {{ pct(marketplace.listings.expired_pct) }})
                </p>
              </div>
              <div class="col-6 col-md-3">
                <h4>{{ hours(marketplace.listings.avg_hours_to_sell) }}</h4><p class="mb-0 small">
                  Tiempo medio hasta vender
                </p>
              </div>
              <div class="col-6 col-md-3">
                <h4 :class="(marketplace.escrows.dispute_pct ?? 0) > 5 ? 'text-danger' : ''">
                  {{ pct(marketplace.escrows.dispute_pct) }}
                </h4><p class="mb-0 small">
                  Con disputa ({{ marketplace.escrows.disputed }})
                </p>
              </div>
            </div>
            <p class="small mb-2">
              <strong>Salud operativa</strong> (lo que <code>marketplace:expire</code> debería haber resuelto):
              <span class="badge ms-1" :class="marketplace.health.overdue_escrows ? 'bg-danger' : 'bg-success'">Escrows vencidos: {{ marketplace.health.overdue_escrows }}</span>
              <span class="badge ms-1" :class="marketplace.health.stale_orders ? 'bg-danger' : 'bg-success'">Órdenes abandonadas: {{ marketplace.health.stale_orders }}</span>
              <span class="badge ms-1" :class="marketplace.health.expired_still_active ? 'bg-danger' : 'bg-success'">Listings vencidos activos: {{ marketplace.health.expired_still_active }}</span>
            </p>
            <p class="small mb-1">
              <strong>Publicaciones:</strong>
              <span v-for="[k, v] in entries(marketplace.listings.by_status)" :key="k" class="badge bg-secondary ms-1">{{ k }}: {{ v }}</span>
            </p>
            <p class="small mb-1">
              <strong>Órdenes:</strong>
              <span v-for="[k, v] in entries(marketplace.orders.by_status)" :key="k" class="badge bg-secondary ms-1">{{ k }}: {{ v }}</span>
            </p>
            <p class="small mb-3">
              <strong>Resolución de disputas</strong> (media {{ hours(marketplace.escrows.avg_hours_to_resolve) }}):
              <span v-for="[k, v] in entries(marketplace.escrows.resolutions)" :key="k" class="badge bg-secondary ms-1">{{ k }}: {{ v }}</span>
              <span v-if="!entries(marketplace.escrows.resolutions).length" class="text-muted">sin disputas resueltas</span>
            </p>
            <table v-if="marketplace.trades.length" class="table table-sm mb-0">
              <thead>
                <tr>
                  <th>Moneda</th><th class="text-end">
                    Ventas
                  </th><th class="text-end">
                    Volumen
                  </th><th class="text-end">
                    Comisiones
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="t in marketplace.trades" :key="t.currency">
                  <td>{{ t.currency }}</td>
                  <td class="text-end">
                    {{ t.trades }}
                  </td>
                  <td class="text-end">
                    {{ t.volume.toFixed(2) }}
                  </td>
                  <td class="text-end">
                    {{ t.fees.toFixed(2) }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </template>

      <div v-if="antiCheatError" class="alert alert-warning">
        {{ antiCheatError }}
      </div>
      <template v-if="antiCheat">
        <div class="card mb-3">
          <div class="card-header">
            <h5 class="card-title mb-0">
              Anti-trampa
            </h5>
          </div>
          <div class="card-body">
            <div class="row text-center mb-3">
              <div class="col-6 col-md-3">
                <h4>{{ antiCheat.flags.total }}</h4><p class="mb-0 small">
                  Señales ({{ antiCheat.flags.users }} jugadores)
                </p>
              </div>
              <div class="col-6 col-md-3">
                <h4>{{ antiCheat.suspensions.created }}</h4><p class="mb-0 small">
                  Suspensiones ({{ antiCheat.suspensions.active_now }} activas ahora)
                </p>
              </div>
              <div class="col-6 col-md-3">
                <h4>{{ hours(antiCheat.suspensions.avg_hours_to_resolve) }}</h4><p class="mb-0 small">
                  Tiempo medio hasta resolver
                </p>
              </div>
              <div class="col-6 col-md-3">
                <h4 :class="(antiCheat.suspensions.false_positive_pct ?? 0) > 30 ? 'text-danger' : ''">
                  {{ pct(antiCheat.suspensions.false_positive_pct) }}
                </h4><p class="mb-0 small">
                  Falsos positivos
                </p>
              </div>
            </div>
            <table class="table table-sm">
              <thead>
                <tr>
                  <th>Señal</th><th class="text-end">
                    Señales
                  </th><th class="text-end">
                    Jugadores
                  </th><th class="text-end">
                    Suspensiones
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="s in antiCheat.flags.by_signal" :key="s.signal">
                  <td>{{ s.label }}</td>
                  <td class="text-end">
                    {{ s.flags }}
                  </td>
                  <td class="text-end">
                    {{ s.users }}
                  </td>
                  <td class="text-end">
                    {{ s.suspensions }}
                  </td>
                </tr>
              </tbody>
            </table>
            <p class="small mb-1">
              <strong>Por juego:</strong>
              <span v-for="g in antiCheat.flags.by_game" :key="g.game" class="badge bg-secondary ms-1">{{ g.game }}: {{ g.flags }}</span>
            </p>
            <p class="small mb-0">
              <strong>Resultado de suspensiones resueltas:</strong>
              <span v-for="o in antiCheat.suspensions.outcomes.filter(x => x.count)" :key="o.code" class="badge bg-secondary ms-1">{{ o.label }}: {{ o.count }}</span>
            </p>
          </div>
        </div>
      </template>
    </template>
  </div>
</template>
