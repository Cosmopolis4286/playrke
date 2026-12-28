<script setup lang="ts">
import PageHeader from '@js/Components/Common/PageHeader/PageHeader.vue'
import { crumbs } from '@js/Components/Common/Breadcrumb/breadcrumbs'
/** Conversión de referidos: registrados con código → correo verificado → depósito → XP, por referente. */
import { computed, onMounted, ref } from 'vue'
import Swal from 'sweetalert2'
import { useReferralConversion } from '@js/composables/growth/useReferralConversion'
import { useReferralAwards } from '@js/composables/growth/useReferralAwards'
import type { ReferralAwardRow } from '@js/types/growth/growth'

defineProps<{ title?: string }>()

const iso = (d: Date): string => d.toISOString().slice(0, 10)
const from = ref(iso(new Date(Date.now() - 29 * 86400000)))
const to = ref(iso(new Date()))
const invalidRange = computed(() => !!from.value && !!to.value && from.value > to.value)

const { data, loading, error, load } = useReferralConversion()
const reload = (): Promise<void> => (invalidRange.value ? Promise.resolve() : load(from.value, to.value))

const awards = useReferralAwards()
const awardLabel: Record<string, string> = { pending_review: 'En revisión', granted: 'Dado', rejected: 'Rechazado', revoked: 'Revertido' }

async function decide(row: ReferralAwardRow, action: 'approve' | 'reject' | 'revoke'): Promise<void> {
  const needsReason = action === 'revoke'
  const res = await Swal.fire({
    title: { approve: 'Aprobar premio', reject: 'Rechazar premio', revoke: 'Revertir premio' }[action],
    text: action === 'approve' ? `Se entregarán ${row.xp} XP a ${row.referrer}.` : action === 'revoke' ? `Se restarán ${row.xp} XP a ${row.referrer}.` : 'No se entregará XP.',
    input: needsReason || action === 'reject' ? 'text' : undefined,
    inputPlaceholder: needsReason ? 'Motivo (obligatorio)' : 'Motivo (opcional)',
    inputValidator: (v: string) => (needsReason && !v.trim() ? 'Indica el motivo' : null),
    showCancelButton: true
  })
  if (!res.isConfirmed) return
  if (await awards.act(row, action, typeof res.value === 'string' ? res.value.trim() || undefined : undefined)) {
    await reload()
  }
}

onMounted(() => { reload(); awards.load(true) })
</script>

<template>
  <div class="container-fluid">
    <PageHeader
      icon="fa-user-plus"
      title="Referidos"
      :breadcrumb-items="crumbs('Crecimiento', 'Referidos')"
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

      <div class="card mb-3">
        <div class="card-body small">
          Tiempo medio hasta verificar el correo:
          <b>{{ data.totals.avg_verify_minutes === null ? '—' : data.totals.avg_verify_minutes + ' min' }}</b>
          · hasta el primer depósito:
          <b>{{ data.totals.avg_deposit_hours === null ? '—' : data.totals.avg_deposit_hours + ' h' }}</b>
          · por revisar: <b :class="data.pending_review ? 'text-warning' : ''">{{ data.pending_review }}</b>
        </div>
        <div v-if="data.by_day.length" class="table-responsive">
          <table class="table table-sm mb-0">
            <thead>
              <tr>
                <th>Día</th><th class="text-end">
                  Referidos
                </th><th class="text-end">
                  Verificados
                </th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="d in data.by_day" :key="d.day">
                <td>{{ d.day }}</td><td class="text-end">
                  {{ d.referred }}
                </td><td class="text-end">
                  {{ d.verified }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </template>

    <div class="card mb-3">
      <div class="card-header d-flex align-items-center gap-2">
        <h5 class="card-title mb-0">
          Premios de referido
        </h5>
        <select v-model="awards.status.value" class="form-select form-select-sm w-auto ms-auto" @change="awards.load(true)">
          <option value="pending_review">
            En revisión (misma IP)
          </option>
          <option value="granted">
            Dados
          </option>
          <option value="rejected">
            Rechazados
          </option>
          <option value="revoked">
            Revertidos
          </option>
          <option value="all">
            Todos
          </option>
        </select>
      </div>
      <div v-if="awards.error.value" class="alert alert-warning m-2">
        {{ awards.error.value }}
      </div>
      <div class="table-responsive">
        <table class="table table-sm mb-0">
          <thead>
            <tr>
              <th>Referente</th><th>Referido</th><th class="text-end">
                XP
              </th><th>Estado</th><th>IP</th><th>Fecha</th><th />
            </tr>
          </thead>
          <tbody>
            <tr v-for="a in awards.rows.value" :key="a.id">
              <td>{{ a.referrer ?? '—' }}</td>
              <td>{{ a.referred ?? '—' }}</td>
              <td class="text-end">
                {{ a.xp }}
              </td>
              <td>
                <span class="badge bg-secondary">{{ awardLabel[a.status] ?? a.status }}</span>
                <span v-if="a.reason" class="small text-muted ms-1" :title="a.reason">· {{ a.reason }}</span>
              </td>
              <td>{{ a.ip ?? '—' }}</td>
              <td>{{ a.created_at }}</td>
              <td class="text-end text-nowrap">
                <template v-if="a.status === 'pending_review'">
                  <button type="button" class="btn btn-xs btn-outline-success me-1" @click="decide(a, 'approve')">
                    Aprobar
                  </button>
                  <button type="button" class="btn btn-xs btn-outline-secondary" @click="decide(a, 'reject')">
                    Rechazar
                  </button>
                </template>
                <button
                  v-else-if="a.status === 'granted'"
                  type="button"
                  class="btn btn-xs btn-outline-danger"
                  @click="decide(a, 'revoke')"
                >
                  Revertir
                </button>
              </td>
            </tr>
            <tr v-if="!awards.loading.value && awards.rows.value.length === 0">
              <td colspan="7" class="text-center text-muted">
                Sin premios en este estado.
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <div v-if="awards.hasMore.value" class="text-center p-2">
        <button
          type="button"
          class="btn btn-sm btn-outline-primary"
          :disabled="awards.loading.value"
          @click="awards.loadMore()"
        >
          Ver más
        </button>
      </div>
    </div>
  </div>
</template>
