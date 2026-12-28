<script setup lang="ts">
import PageHeader from '@js/Components/Common/PageHeader/PageHeader.vue'
import { crumbs } from '@js/Components/Common/Breadcrumb/breadcrumbs'
/** Niveles y XP: jugadores por nivel, XP repartido por origen y día, mayores grants e historial por jugador. */
import { computed, onMounted, ref } from 'vue'
import { useXpOutcomes } from '@js/composables/growth/useXpOutcomes'

defineProps<{ title?: string }>()

const iso = (d: Date): string => d.toISOString().slice(0, 10)
const from = ref(iso(new Date(Date.now() - 29 * 86400000)))
const to = ref(iso(new Date()))
const username = ref('')
const invalidRange = computed(() => !!from.value && !!to.value && from.value > to.value)

const { data, history, loading, error, historyError, load, loadHistory } = useXpOutcomes()
const reload = (): Promise<void> => (invalidRange.value ? Promise.resolve() : load(from.value, to.value))
const search = (): Promise<void> => (username.value.trim() ? loadHistory(username.value.trim()) : Promise.resolve())
const signed = (n: number): string => (n > 0 ? `+${n}` : String(n))

onMounted(reload)
</script>

<template>
  <div class="container-fluid">
    <PageHeader
      icon="fa-level-up-alt"
      title="Niveles y XP"
      :breadcrumb-items="crumbs('Crecimiento', 'Niveles y XP')"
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
    <template v-else-if="data">
      <div class="row text-center mb-3">
        <div class="col-6 col-md-3">
          <h4>{{ data.totals.players_with_level }}</h4><p class="mb-0 small">
            Jugadores con nivel
          </p>
        </div>
        <div class="col-6 col-md-3">
          <h4>{{ data.totals.xp_granted }}</h4><p class="mb-0 small">
            XP repartido
          </p>
        </div>
        <div class="col-6 col-md-3">
          <h4>{{ data.totals.xp_reverted }}</h4><p class="mb-0 small">
            XP revertido
          </p>
        </div>
        <div class="col-6 col-md-3">
          <h4>{{ data.totals.max_level_reached }}</h4><p class="mb-0 small">
            Nivel más alto
          </p>
        </div>
      </div>

      <div class="row">
        <div class="col-md-6">
          <h6>XP por origen</h6>
          <table class="table table-sm">
            <thead>
              <tr>
                <th>Origen</th><th class="text-end">
                  Movimientos
                </th><th class="text-end">
                  Repartido
                </th><th class="text-end">
                  Revertido
                </th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="s in data.by_source" :key="s.source">
                <td>{{ s.source }}</td>
                <td class="text-end">
                  {{ s.movements }}
                </td>
                <td class="text-end">
                  {{ s.granted }}
                </td>
                <td class="text-end">
                  {{ s.reverted }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <div class="col-md-6">
          <h6>Jugadores por nivel</h6>
          <p class="small">
            <span v-for="l in data.levels" :key="l.level" class="badge bg-secondary me-1">Nivel {{ l.level }}: {{ l.players }}</span>
          </p>
          <h6>Mayores grants del rango</h6>
          <table class="table table-sm">
            <tbody>
              <tr v-for="(g, i) in data.top_grants" :key="i">
                <td>{{ g.username }}</td><td>{{ g.source }}</td><td class="text-end">
                  +{{ g.amount }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </template>

    <hr>
    <h6>Historial de un jugador</h6>
    <form class="row g-2 mb-2" @submit.prevent="search">
      <div class="col-8 col-md-4">
        <input v-model="username" class="form-control" placeholder="username exacto">
      </div>
      <div class="col-4 col-md-2">
        <button class="btn btn-outline-primary w-100" type="submit">
          Buscar
        </button>
      </div>
    </form>
    <div v-if="historyError" class="alert alert-warning">
      {{ historyError }}
    </div>
    <template v-if="history">
      <p class="small">
        <strong>{{ history.username }}</strong> · nivel {{ history.level }} · {{ history.total_xp }} XP totales (últimos {{ history.transactions.length }} movimientos)
      </p>
      <table class="table table-sm">
        <thead>
          <tr>
            <th>Fecha</th><th>Origen</th><th>Motivo</th><th class="text-end">
              XP
            </th><th class="text-end">
              Total
            </th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="(t, i) in history.transactions" :key="i">
            <td>{{ t.at ? new Date(t.at).toLocaleString() : '—' }}</td>
            <td>{{ t.source }}</td>
            <td>{{ t.reason }}</td>
            <td class="text-end" :class="t.amount < 0 ? 'text-danger' : ''">
              {{ signed(t.amount) }}
            </td>
            <td class="text-end">
              {{ t.total_after }}
            </td>
          </tr>
        </tbody>
      </table>
    </template>
  </div>
</template>
