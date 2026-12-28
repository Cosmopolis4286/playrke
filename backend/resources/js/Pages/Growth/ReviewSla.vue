<script setup lang="ts">
import PageHeader from '@js/Components/Common/PageHeader/PageHeader.vue'
import { crumbs } from '@js/Components/Common/Breadcrumb/breadcrumbs'
/** SLA de revisiones manuales: cuánto tardan KYC, depósitos y retiros, y por qué se rechaza el KYC. */
import { computed, onMounted, ref } from 'vue'
import { useReviewSla } from '@js/composables/growth/useReviewSla'

defineProps<{ title?: string }>()

const iso = (d: Date): string => d.toISOString().slice(0, 10)
const from = ref(iso(new Date(Date.now() - 29 * 86400000)))
const to = ref(iso(new Date()))
const invalidRange = computed(() => !!from.value && !!to.value && from.value > to.value)

const { sla, loading, error, load } = useReviewSla()
const reload = (): Promise<void> => (invalidRange.value ? Promise.resolve() : load(from.value, to.value))
const h = (n: number | null): string => (n === null ? '—' : `${n} h`)
const pct = (n: number | null): string => (n === null ? '—' : `${n}%`)

onMounted(reload)
</script>

<template>
  <div class="container-fluid">
    <PageHeader
      icon="fa-stopwatch"
      title="SLA de revisiones"
      :breadcrumb-items="crumbs('Crecimiento', 'SLA de revisiones')"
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
    <template v-else-if="sla">
      <p class="text-muted small">
        Objetivo: resolver en {{ sla.sla_hours }} h. Tiempos desde que el usuario envía hasta que un administrador resuelve.
      </p>

      <div class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            Verificación KYC
          </h5>
        </div>
        <div class="card-body">
          <div class="row text-center">
            <div class="col-6 col-md-2">
              <h5>{{ sla.kyc.submitted }}</h5><p class="mb-0 small">
                Enviados
              </p>
            </div>
            <div class="col-6 col-md-2">
              <h5>{{ sla.kyc.approved }} / {{ sla.kyc.rejected }}</h5><p class="mb-0 small">
                Aprobados / rechazados
              </p>
            </div>
            <div class="col-6 col-md-2">
              <h5>{{ h(sla.kyc.median_hours) }}</h5><p class="mb-0 small">
                Mediana (p90 {{ h(sla.kyc.p90_hours) }})
              </p>
            </div>
            <div class="col-6 col-md-2">
              <h5 :class="(sla.kyc.within_sla_pct ?? 100) < 80 ? 'text-danger' : 'text-success'">
                {{ pct(sla.kyc.within_sla_pct) }}
              </h5><p class="mb-0 small">
                Dentro del objetivo
              </p>
            </div>
            <div class="col-6 col-md-2">
              <h5>{{ sla.kyc.pending_now }}</h5><p class="mb-0 small">
                Pendientes ahora
              </p>
            </div>
            <div class="col-6 col-md-2">
              <h5>{{ h(sla.kyc.oldest_pending_hours) }}</h5><p class="mb-0 small">
                El más antiguo
              </p>
            </div>
          </div>
          <h6 class="mt-3">
            Motivos de rechazo
          </h6>
          <table class="table table-sm mb-0">
            <tbody>
              <tr v-for="c in sla.kyc.rejection_codes" :key="c.code">
                <td>{{ c.label }}</td>
                <td class="text-end">
                  {{ c.count }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <div v-for="m in sla.movements" :key="m.type" class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            {{ m.label }} con aprobación manual
          </h5>
        </div>
        <div class="card-body row text-center">
          <div class="col-6 col-md-2">
            <h5>{{ m.resolved }}</h5><p class="mb-0 small">
              Resueltos ({{ m.rejected }} rechazados)
            </p>
          </div>
          <div class="col-6 col-md-2">
            <h5>{{ h(m.median_hours) }}</h5><p class="mb-0 small">
              Mediana (p90 {{ h(m.p90_hours) }})
            </p>
          </div>
          <div class="col-6 col-md-2">
            <h5 :class="(m.within_sla_pct ?? 100) < 80 ? 'text-danger' : 'text-success'">
              {{ pct(m.within_sla_pct) }}
            </h5><p class="mb-0 small">
              Dentro del objetivo
            </p>
          </div>
          <div class="col-6 col-md-3">
            <h5>{{ m.pending_now }}</h5><p class="mb-0 small">
              Pendientes ahora
            </p>
          </div>
          <div class="col-6 col-md-3">
            <h5>{{ h(m.oldest_pending_hours) }}</h5><p class="mb-0 small">
              El más antiguo
            </p>
          </div>
          <div v-if="m.rejected" class="col-12 text-start mt-3">
            <h6>Motivos de rechazo</h6>
            <table class="table table-sm mb-0">
              <tbody>
                <tr v-for="c in m.rejection_codes.filter(x => x.count)" :key="c.code">
                  <td>{{ c.label }}</td>
                  <td class="text-end">
                    {{ c.count }}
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
