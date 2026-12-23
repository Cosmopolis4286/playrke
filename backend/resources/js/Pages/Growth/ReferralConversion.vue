<script setup lang="ts">
/** Conversión de referidos: registrados con código → correo verificado → depósito → XP, por referente. */
import { computed, onMounted, ref } from 'vue'
import { useReferralConversion } from '@js/composables/growth/useReferralConversion'

defineProps<{ title?: string }>()

const iso = (d: Date): string => d.toISOString().slice(0, 10)
const from = ref(iso(new Date(Date.now() - 29 * 86400000)))
const to = ref(iso(new Date()))
const invalidRange = computed(() => !!from.value && !!to.value && from.value > to.value)

const { data, loading, error, load } = useReferralConversion()
const reload = (): Promise<void> => (invalidRange.value ? Promise.resolve() : load(from.value, to.value))

onMounted(reload)
</script>

<template>
  <div class="container-fluid">
    <h4 class="mb-3">
      Referidos
    </h4>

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
            <h4>{{ data.totals.referred }}</h4><p class="mb-0 small">
              Referidos ({{ data.totals.share_of_registrations_pct }}% de los registros)
            </p>
          </div>
          <div class="col-6 col-md-2">
            <h4>{{ data.totals.verified }}</h4><p class="mb-0 small">
              Verificaron correo ({{ data.totals.verified_pct }}%)
            </p>
          </div>
          <div class="col-6 col-md-2">
            <h4 class="text-success">
              {{ data.totals.depositors }}
            </h4><p class="mb-0 small">
              Depositaron ({{ data.totals.deposit_pct }}%)
            </p>
          </div>
          <div class="col-6 col-md-2">
            <h4>{{ data.totals.rewarded }}</h4><p class="mb-0 small">
              Con XP otorgado ({{ data.totals.xp }} XP)
            </p>
          </div>
          <div class="col-6 col-md-2">
            <h4 :class="data.totals.revoked ? 'text-danger' : ''">
              {{ data.totals.revoked }}
            </h4><p class="mb-0 small">
              XP revocado
            </p>
          </div>
          <div class="col-6 col-md-2">
            <h4 :class="data.totals.same_ip ? 'text-warning' : ''">
              {{ data.totals.same_ip }}
            </h4><p class="mb-0 small">
              Misma IP que el referente
            </p>
          </div>
        </div>
      </div>

      <div class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            Principales referentes
          </h5>
        </div>
        <div class="table-responsive">
          <table class="table table-sm mb-0">
            <thead>
              <tr>
                <th>Referente</th><th class="text-end">
                  Referidos
                </th><th class="text-end">
                  Verificados
                </th><th class="text-end">
                  Depositantes
                </th>
                <th class="text-end">
                  Conv.
                </th><th class="text-end">
                  XP
                </th><th class="text-end">
                  Misma IP
                </th><th class="text-end">
                  Revocados
                </th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="r in data.referrers" :key="r.username">
                <td>
                  {{ r.username }}
                  <span v-if="r.suspicious" class="badge bg-danger ms-1">Revisar</span>
                </td>
                <td class="text-end">
                  {{ r.referred }}
                </td>
                <td class="text-end">
                  {{ r.verified }}
                </td>
                <td class="text-end">
                  {{ r.depositors }}
                </td>
                <td class="text-end">
                  {{ r.deposit_pct }}%
                </td>
                <td class="text-end">
                  {{ r.xp }}
                </td>
                <td class="text-end">
                  {{ r.same_ip }}
                </td>
                <td class="text-end">
                  {{ r.revoked }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </template>
  </div>
</template>
