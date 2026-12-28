<script setup lang="ts">
import { crumbs } from '@js/Components/Common/Breadcrumb/breadcrumbs'
import { computed, reactive, ref } from 'vue'
import { router } from '@inertiajs/vue3'

import PageHeader from '@/js/Components/Common/PageHeader/PageHeader.vue'
import Modal from '@/js/Components/Common/Modal/Modal.vue'

import backendClient from '@/js/plugins/axios'
import { showToast } from '@/js/utils/toastNotify'

interface BalanceRow {
  agency: string
  currency_id: string
  currency_code: string | null
  currency_symbol: string | null
  owed: number
  confirmed: number
  pending: number
  balance: number
}
interface RemittanceRow {
  id: string
  agency: string | null
  amount: number
  currency_code: string | null
  currency_symbol: string | null
  reference: string | null
  account: string | null
  notes: string | null
  status: 'PENDING' | 'CONFIRMED' | 'DISPUTED'
  has_proof: boolean
  proof_url: string | null
  resolution_notes: string | null
  created_at: string | null
  resolved_at: string | null
}
interface AccountRow {
  id: string
  currency_id: string
  currency_code: string | null
  method: string
  label: string
  bank_name: string | null
  holder_name: string
  holder_document: string | null
  account_identifier: string
  status: 'ACTIVE' | 'INACTIVE'
}

const props = defineProps<{
  title: string
  role: string
  balances: BalanceRow[]
  remittances: RemittanceRow[]
  accounts: AccountRow[]
  currencies: { id: string; iso_code: string }[]
  methods: { value: string; label: string }[]
}>()

const isAgency = computed(() => props.role === 'subsidiary')
const isCommerce = computed(() => props.role === 'commerce')

const STATUS: Record<RemittanceRow['status'], { label: string; badge: string }> = {
  PENDING: { label: 'Por confirmar', badge: 'badge bg-warning text-dark' },
  CONFIRMED: { label: 'Confirmada', badge: 'badge bg-success' },
  DISPUTED: { label: 'Disputada', badge: 'badge bg-danger' }
}

const money = (n: number, symbol?: string | null): string => `${symbol ?? ''}${n.toFixed(2)}`
const when = (iso: string | null): string => (iso ? new Date(iso).toLocaleString() : '—')
const errorMessage = (e: unknown, fallback: string): string =>
  (e as { response?: { data?: { message?: string } } })?.response?.data?.message ?? fallback

/* --------------------------- Declarar remesa (agencia) --------------------------- */

const showDeclare = ref(false)
const sending = ref(false)
const form = reactive({ currency_id: '', amount: '', reference: '', receiving_account_id: '', notes: '' })
const proof = ref<File | null>(null)

const accountsForCurrency = computed(() => props.accounts.filter(a => a.currency_id === form.currency_id))
const balanceForCurrency = computed(() => props.balances.find(b => b.currency_id === form.currency_id)?.balance ?? 0)

function openDeclare(row?: BalanceRow): void {
  form.currency_id = row?.currency_id ?? props.balances[0]?.currency_id ?? ''
  form.amount = row && row.balance > 0 ? row.balance.toFixed(2) : ''
  form.reference = ''
  form.receiving_account_id = ''
  form.notes = ''
  proof.value = null
  showDeclare.value = true
}

function onProof(e: Event): void {
  proof.value = (e.target as HTMLInputElement).files?.[0] ?? null
}

async function submitDeclare(): Promise<void> {
  sending.value = true
  try {
    const body = new FormData()
    body.append('currency_id', form.currency_id)
    body.append('amount', form.amount)
    body.append('reference', form.reference)
    if (form.receiving_account_id) body.append('receiving_account_id', form.receiving_account_id)
    if (form.notes) body.append('notes', form.notes)
    if (proof.value) body.append('proof', proof.value)
    await backendClient.post('/bingo/remittances', body, { headers: { 'Content-Type': 'multipart/form-data' } })
    showToast('Remesa declarada. Tu comercializadora debe confirmarla.', 'success')
    showDeclare.value = false
    router.reload()
  } catch (e) {
    showToast(errorMessage(e, 'No se pudo declarar la remesa'), 'error')
  } finally {
    sending.value = false
  }
}

/* --------------------------- Confirmar / disputar (comercializadora) --------------------------- */

async function resolve(r: RemittanceRow, action: 'confirm' | 'dispute'): Promise<void> {
  let notes: string | null = null
  if (action === 'dispute') {
    notes = window.prompt('Motivo de la disputa (el dinero no llegó, monto distinto…):')
    if (notes === null) return
  }
  try {
    await backendClient.post(`/bingo/remittances/${r.id}/${action}`, { notes })
    showToast(action === 'confirm' ? 'Remesa confirmada' : 'Remesa disputada', 'success')
    router.reload()
  } catch (e) {
    showToast(errorMessage(e, 'No se pudo actualizar la remesa'), 'error')
  }
}

/* --------------------------- Cuentas receptoras (comercializadora) --------------------------- */

const showAccount = ref(false)
const accountForm = reactive({
  currency_id: '', method: '', label: '', bank_name: '', holder_name: '', holder_document: '', account_identifier: ''
})

function openAccount(): void {
  Object.assign(accountForm, {
    currency_id: props.currencies[0]?.id ?? '', method: props.methods[0]?.value ?? '', label: '',
    bank_name: '', holder_name: '', holder_document: '', account_identifier: ''
  })
  showAccount.value = true
}

async function submitAccount(): Promise<void> {
  try {
    await backendClient.post('/bingo/remittances/accounts', { ...accountForm })
    showToast('Cuenta agregada', 'success')
    showAccount.value = false
    router.reload()
  } catch (e) {
    showToast(errorMessage(e, 'No se pudo guardar la cuenta'), 'error')
  }
}

async function toggleAccount(a: AccountRow): Promise<void> {
  try {
    await backendClient.patch(`/bingo/remittances/accounts/${a.id}/toggle`)
    router.reload()
  } catch (e) {
    showToast(errorMessage(e, 'No se pudo cambiar la cuenta'), 'error')
  }
}
</script>

<template>
  <div class="container-fluid py-3">
    <PageHeader
      :breadcrumb-items="crumbs('Bingo', 'Remesas')"
      :title="title"
      :subtitle="isAgency
        ? 'Lo que has cobrado de tus vendedores y debes remitir a tu comercializadora'
        : 'Remesas de tus agencias hacia tus cuentas'"
      icon="fa-building-columns"
    />

    <!-- Saldos -->
    <div class="row g-3 mb-4">
      <div v-if="!balances.length" class="col-12 text-muted">
        Aún no hay pagos validados por agencias.
      </div>
      <div v-for="b in balances" :key="`${b.agency}-${b.currency_id}`" class="col-md-6 col-xl-4">
        <div class="card h-100">
          <div class="card-body">
            <div class="d-flex justify-content-between align-items-start">
              <div>
                <div class="fw-semibold">
                  {{ b.agency }}
                </div>
                <div class="text-muted small">
                  {{ b.currency_code }}
                </div>
              </div>
              <button v-if="isAgency && b.balance > 0" class="btn btn-sm btn-primary" @click="openDeclare(b)">
                Declarar remesa
              </button>
            </div>
            <div class="display-6 my-2">
              {{ money(b.balance, b.currency_symbol) }}
            </div>
            <div class="small text-muted">
              Neto cobrado {{ money(b.owed, b.currency_symbol) }} ·
              Confirmado {{ money(b.confirmed, b.currency_symbol) }} ·
              Por confirmar {{ money(b.pending, b.currency_symbol) }}
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- Cuentas receptoras -->
    <div v-if="isCommerce || isAgency" class="card mb-4">
      <div class="card-header d-flex justify-content-between align-items-center">
        <span class="fw-semibold">{{ isCommerce ? 'Mis cuentas receptoras' : 'Cuentas de tu comercializadora' }}</span>
        <button v-if="isCommerce" class="btn btn-sm btn-outline-primary" @click="openAccount">
          Agregar cuenta
        </button>
      </div>
      <div class="table-responsive">
        <table class="table mb-0 align-middle">
          <thead><tr><th>Etiqueta</th><th>Moneda</th><th>Titular</th><th>Cuenta</th><th>Estado</th><th /></tr></thead>
          <tbody>
            <tr v-if="!accounts.length">
              <td colspan="6" class="text-muted">
                Sin cuentas registradas.
              </td>
            </tr>
            <tr v-for="a in accounts" :key="a.id">
              <td>
                {{ a.label }}<div class="small text-muted">
                  {{ a.bank_name }}
                </div>
              </td>
              <td>{{ a.currency_code }}</td>
              <td>
                {{ a.holder_name }}<div class="small text-muted">
                  {{ a.holder_document }}
                </div>
              </td>
              <td><code>{{ a.account_identifier }}</code></td>
              <td><span :class="a.status === 'ACTIVE' ? 'badge bg-success' : 'badge bg-secondary'">{{ a.status === 'ACTIVE' ? 'Activa' : 'Inactiva' }}</span></td>
              <td class="text-end">
                <button v-if="isCommerce" class="btn btn-sm btn-outline-secondary" @click="toggleAccount(a)">
                  {{ a.status === 'ACTIVE' ? 'Desactivar' : 'Activar' }}
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Historial -->
    <div class="card">
      <div class="card-header fw-semibold">
        Remesas
      </div>
      <div class="table-responsive">
        <table class="table mb-0 align-middle">
          <thead>
            <tr><th>Fecha</th><th>Agencia</th><th>Monto</th><th>Referencia</th><th>Cuenta</th><th>Estado</th><th /></tr>
          </thead>
          <tbody>
            <tr v-if="!remittances.length">
              <td colspan="7" class="text-muted">
                Sin remesas.
              </td>
            </tr>
            <tr v-for="r in remittances" :key="r.id">
              <td>{{ when(r.created_at) }}</td>
              <td>{{ r.agency }}</td>
              <td class="fw-semibold">
                {{ money(r.amount, r.currency_symbol) }} <small class="text-muted">{{ r.currency_code }}</small>
              </td>
              <td>
                {{ r.reference }}<div v-if="r.notes" class="small text-muted">
                  {{ r.notes }}
                </div>
              </td>
              <td>{{ r.account ?? '—' }}</td>
              <td>
                <span :class="STATUS[r.status].badge">{{ STATUS[r.status].label }}</span>
                <div v-if="r.resolution_notes" class="small text-muted">
                  {{ r.resolution_notes }}
                </div>
              </td>
              <td class="text-end text-nowrap">
                <a
                  v-if="r.proof_url"
                  :href="r.proof_url"
                  target="_blank"
                  rel="noopener"
                  class="btn btn-sm btn-outline-secondary me-1"
                >Comprobante</a>
                <template v-if="isCommerce && r.status === 'PENDING'">
                  <button class="btn btn-sm btn-success me-1" @click="resolve(r, 'confirm')">
                    Confirmar
                  </button>
                  <button class="btn btn-sm btn-outline-danger" @click="resolve(r, 'dispute')">
                    Disputar
                  </button>
                </template>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Modal: declarar remesa -->
    <Modal v-model="showDeclare" title="Declarar remesa" icon="fa-paper-plane">
      <form @submit.prevent="submitDeclare">
        <div class="mb-3">
          <label class="form-label">Moneda</label>
          <select v-model="form.currency_id" class="form-select" required>
            <option v-for="b in balances" :key="b.currency_id" :value="b.currency_id">
              {{ b.currency_code }}
            </option>
          </select>
        </div>
        <div class="mb-3">
          <label class="form-label">Monto <small class="text-muted">(máx. {{ balanceForCurrency.toFixed(2) }})</small></label>
          <input
            v-model="form.amount"
            type="number"
            step="0.01"
            min="0.01"
            :max="balanceForCurrency"
            class="form-control"
            required
          >
        </div>
        <div class="mb-3">
          <label class="form-label">Cuenta de la comercializadora</label>
          <select v-model="form.receiving_account_id" class="form-select">
            <option value="">
              — Sin especificar —
            </option>
            <option v-for="a in accountsForCurrency" :key="a.id" :value="a.id">
              {{ a.label }} · {{ a.account_identifier }}
            </option>
          </select>
        </div>
        <div class="mb-3">
          <label class="form-label">Referencia del pago</label>
          <input
            v-model="form.reference"
            type="text"
            maxlength="100"
            class="form-control"
            required
          >
        </div>
        <div class="mb-3">
          <label class="form-label">Comprobante (JPG/PNG, máx. 2 MB)</label>
          <input
            type="file"
            accept="image/jpeg,image/png"
            class="form-control"
            @change="onProof"
          >
        </div>
        <div class="mb-3">
          <label class="form-label">Notas</label>
          <textarea
            v-model="form.notes"
            rows="2"
            maxlength="500"
            class="form-control"
          />
        </div>
        <button type="submit" class="btn btn-primary w-100" :disabled="sending">
          {{ sending ? 'Enviando…' : 'Declarar remesa' }}
        </button>
      </form>
    </Modal>

    <!-- Modal: cuenta receptora -->
    <Modal v-model="showAccount" title="Nueva cuenta receptora" icon="fa-building-columns">
      <form @submit.prevent="submitAccount">
        <div class="row g-2">
          <div class="col-6">
            <label class="form-label">Moneda</label>
            <select v-model="accountForm.currency_id" class="form-select" required>
              <option v-for="c in currencies" :key="c.id" :value="c.id">
                {{ c.iso_code }}
              </option>
            </select>
          </div>
          <div class="col-6">
            <label class="form-label">Método</label>
            <select v-model="accountForm.method" class="form-select" required>
              <option v-for="m in methods" :key="m.value" :value="m.value">
                {{ m.label }}
              </option>
            </select>
          </div>
          <div class="col-12">
            <label class="form-label">Etiqueta</label><input
              v-model="accountForm.label"
              class="form-control"
              maxlength="80"
              required
            >
          </div>
          <div class="col-12">
            <label class="form-label">Banco</label><input v-model="accountForm.bank_name" class="form-control" maxlength="80">
          </div>
          <div class="col-8">
            <label class="form-label">Titular</label><input
              v-model="accountForm.holder_name"
              class="form-control"
              maxlength="120"
              required
            >
          </div>
          <div class="col-4">
            <label class="form-label">Documento</label><input v-model="accountForm.holder_document" class="form-control" maxlength="40">
          </div>
          <div class="col-12">
            <label class="form-label">Cuenta / identificador</label><input
              v-model="accountForm.account_identifier"
              class="form-control"
              maxlength="120"
              required
            >
          </div>
        </div>
        <button type="submit" class="btn btn-primary w-100 mt-3">
          Guardar
        </button>
      </form>
    </Modal>
  </div>
</template>
