<script setup lang="ts">
import { crumbs } from '@js/Components/Common/Breadcrumb/breadcrumbs'
import { reactive, ref } from 'vue'
import { router } from '@inertiajs/vue3'

import PageHeader from '@/js/Components/Common/PageHeader/PageHeader.vue'

import backendClient from '@/js/plugins/axios'
import { showToast } from '@/js/utils/toastNotify'

interface ClosingRow {
  seller_user_id: string
  seller: string
  currency_id: string
  currency_code: string | null
  currency_symbol: string | null
  cash_expected: number
  cash_count: number
  cash_pending: number
  other_approved: number
  rejected: number
  closing: { id: string; counted: number; expected: number; difference: number; notes: string | null } | null
}

const props = defineProps<{ title: string; date: string; rows: ClosingRow[] }>()

const day = ref(props.date)
const counted = reactive<Record<string, string>>({})
const notes = reactive<Record<string, string>>({})
const busy = ref<string | null>(null)

const keyOf = (r: ClosingRow): string => `${r.seller_user_id}|${r.currency_id}`
const money = (n: number, symbol?: string | null): string => `${symbol ?? ''}${n.toFixed(2)}`
const errorMessage = (e: unknown, fallback: string): string =>
  (e as { response?: { data?: { message?: string } } })?.response?.data?.message ?? fallback

function changeDay(): void {
  router.get('/bingo/cash-closings', { date: day.value }, { preserveState: true })
}

async function close(r: ClosingRow): Promise<void> {
  const key = keyOf(r)
  if (counted[key] === undefined || counted[key] === '') {
    showToast('Indica el efectivo contado', 'error')
    return
  }
  busy.value = key
  try {
    await backendClient.post('/bingo/cash-closings', {
      date: props.date,
      seller_user_id: r.seller_user_id,
      currency_id: r.currency_id,
      counted: counted[key],
      notes: notes[key] || null
    })
    showToast('Caja cerrada', 'success')
    router.reload()
  } catch (e) {
    showToast(errorMessage(e, 'No se pudo cerrar la caja'), 'error')
  } finally {
    busy.value = null
  }
}
</script>

<template>
  <div class="container-fluid py-3">
    <PageHeader
      :breadcrumb-items="crumbs('Bingo', 'Cierres de caja')"
      :title="title"
      subtitle="Contrasta el efectivo entregado por cada vendedor con lo esperado del día"
      icon="fa-cash-register"
    />

    <div class="d-flex align-items-center gap-2 mb-3">
      <label class="form-label mb-0" for="closing-date">Fecha</label>
      <input
        id="closing-date"
        v-model="day"
        type="date"
        class="form-control w-auto"
        @change="changeDay"
      >
    </div>

    <div class="card">
      <div class="table-responsive">
        <table class="table mb-0 align-middle">
          <thead>
            <tr>
              <th>Vendedor</th><th>Moneda</th><th>Efectivo esperado</th><th>Sin revisar</th>
              <th>Otros métodos</th><th>Rechazadas</th><th>Cierre</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="!rows.length">
              <td colspan="7" class="text-muted">
                Sin ventas ese día.
              </td>
            </tr>
            <tr v-for="r in rows" :key="keyOf(r)">
              <td>{{ r.seller }}</td>
              <td>{{ r.currency_code }}</td>
              <td class="fw-semibold">
                {{ money(r.cash_expected, r.currency_symbol) }} <small class="text-muted">({{ r.cash_count }})</small>
              </td>
              <td><span v-if="r.cash_pending" class="badge bg-warning text-dark">{{ r.cash_pending }}</span><span v-else>—</span></td>
              <td>{{ money(r.other_approved, r.currency_symbol) }}</td>
              <td>{{ r.rejected }}</td>
              <td>
                <div v-if="r.closing">
                  <span :class="r.closing.difference === 0 ? 'badge bg-success' : 'badge bg-danger'">
                    {{ r.closing.difference === 0 ? 'Cuadrada' : `Diferencia ${money(r.closing.difference, r.currency_symbol)}` }}
                  </span>
                  <div class="small text-muted">
                    Contado {{ money(r.closing.counted, r.currency_symbol) }}
                  </div>
                </div>
                <div v-else class="d-flex gap-2">
                  <input
                    v-model="counted[keyOf(r)]"
                    type="number"
                    step="0.01"
                    min="0"
                    class="form-control form-control-sm"
                    style="width: 8rem"
                    placeholder="Contado"
                  >
                  <input
                    v-model="notes[keyOf(r)]"
                    type="text"
                    maxlength="500"
                    class="form-control form-control-sm"
                    placeholder="Notas"
                  >
                  <button class="btn btn-sm btn-primary" :disabled="busy === keyOf(r) || r.cash_pending > 0" @click="close(r)">
                    Cerrar
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</template>
