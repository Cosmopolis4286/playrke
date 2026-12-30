<script setup lang="ts">
import { computed, ref } from 'vue'
import axios from 'axios'
import PageHeader from '@js/Components/Common/PageHeader/PageHeader.vue'
import { crumbs } from '@js/Components/Common/Breadcrumb/breadcrumbs'
import { pvpPreview } from '@js/composables/games/trivia/usePvpQueue'
import type { PvpSettings, PvpSettingsProps } from '@js/types/games/trivia/pvp'

const props = defineProps<PvpSettingsProps & { title?: string }>()

/** Lista de números escrita como «1, 2, 5». Las comas decimales no se admiten: separa con coma y usa punto decimal. */
const parseList = (text: string): number[] => text.split(',').map(t => t.trim()).filter(t => t !== '').map(Number)
const listText = (list: number[] | undefined): string => (list ?? []).join(', ')

const enabled = ref(props.settings.enabled)
const legalConfirmed = ref(false)
const rake = ref(props.settings.rake_percent)
const sizesText = ref(listText(props.settings.sizes))
const questions = ref(props.settings.questions)
const seconds = ref(props.settings.seconds_per_question)
const entriesText = ref<Record<string, string>>(Object.fromEntries(props.currencies
  .filter(c => props.settings.entries[c.iso] !== undefined)
  .map(c => [c.iso, listText(props.settings.entries[c.iso])])))
const payoutsText = ref<Record<string, string>>(Object.fromEntries(Object.entries(props.settings.payouts).map(([size, shares]) => [size, listText(shares)])))

const sizes = computed(() => [...new Set(parseList(sizesText.value))].filter(n => Number.isInteger(n)).sort((a, b) => a - b))
const turningOn = computed(() => enabled.value && !props.settings.enabled)
const unusedCurrencies = computed(() => props.currencies.filter(c => entriesText.value[c.iso] === undefined))

const saving = ref(false)
const saved = ref(false)
const message = ref<string | null>(null)
const errors = ref<Record<string, string[]>>({})

function payoutOf(size: number): number[] {
  const shares = parseList(payoutsText.value[String(size)] ?? '')
  return shares.length > 0 ? shares : [100]
}

const payoutSum = (size: number): number => Math.round(payoutOf(size).reduce((a, b) => a + b, 0) * 100) / 100

/** Vista previa por tamaño con la primera entrada de la primera moneda: lo que verá cobrar cada puesto. */
const previews = computed(() => {
  const iso = Object.keys(entriesText.value)[0]
  const entry = iso ? parseList(entriesText.value[iso])[0] : undefined
  if (!iso || !entry || !(entry > 0)) return []
  const symbol = props.currencies.find(c => c.iso === iso)?.symbol ?? ''
  return sizes.value.map(size => {
    const total = payoutSum(size) || 100
    const split = payoutOf(size).map((p, i) => ({ rank: i + 1, percent: p / total }))
    return { size, symbol, entry, ...pvpPreview(entry, size, Number(rake.value) || 0, split) }
  })
})

function payload(): PvpSettings & { legal_confirmed: boolean } {
  return {
    enabled: enabled.value,
    legal_confirmed: legalConfirmed.value,
    rake_percent: Number(rake.value),
    sizes: sizes.value,
    entries: Object.fromEntries(Object.entries(entriesText.value).map(([iso, text]) => [iso, parseList(text)])),
    payouts: Object.fromEntries(sizes.value.map(size => [String(size), payoutOf(size)])),
    questions: Number(questions.value),
    seconds_per_question: Number(seconds.value)
  }
}

async function save(): Promise<void> {
  saving.value = true
  saved.value = false
  message.value = null
  errors.value = {}
  try {
    await axios.put('/trivia-pvp-admin', payload())
    saved.value = true
    message.value = 'Guardado. Rige para las mesas que se arman desde ahora.'
    legalConfirmed.value = false
  } catch (e) {
    const data = (axios.isAxiosError(e) ? e.response?.data : null) as { message?: string, errors?: Record<string, string[]> } | null
    message.value = data?.message ?? 'No se pudo guardar. Inténtalo de nuevo.'
    errors.value = data?.errors ?? {}
  } finally {
    saving.value = false
  }
}

async function reset(): Promise<void> {
  if (!window.confirm('¿Volver a los valores de la configuración del servidor? Se descartan los cambios guardados aquí.')) return
  saving.value = true
  try {
    await axios.delete('/trivia-pvp-admin')
    window.location.reload()
  } catch {
    message.value = 'No se pudo restablecer.'
    saving.value = false
  }
}

function addCurrency(iso: string): void {
  if (iso) entriesText.value = { ...entriesText.value, [iso]: '1, 5, 10' }
}

function removeCurrency(iso: string): void {
  const next = { ...entriesText.value }
  delete next[iso]
  entriesText.value = next
}

const fieldErrors = (key: string): string[] => Object.entries(errors.value).filter(([k]) => k === key || k.startsWith(`${key}.`)).flatMap(([, v]) => v)
const money = (symbol: string, n: number): string => `${symbol}${n.toFixed(2)}`
</script>

<template>
  <div class="container-fluid">
    <PageHeader icon="fa-swords" title="Configuración de Trivia PvP" :breadcrumb-items="crumbs('Trivia', 'Configurar PvP')" />

    <div
      v-if="message"
      class="alert"
      :class="saved ? 'alert-success' : 'alert-danger'"
      role="status"
    >
      {{ message }}
    </div>

    <p class="small text-muted">
      Estos valores mueven dinero real. Un cambio solo afecta a las mesas que se arman después: las ya armadas conservan lo que se cobró.
      <span v-if="has_overrides">Hay valores guardados que pisan la configuración del servidor.</span>
    </p>

    <div class="card mb-3">
      <div class="card-header">
        <h5 class="card-title mb-0">
          Encendido y comisión
        </h5>
      </div>
      <div class="card-body">
        <div class="form-check form-switch mb-2">
          <input
            id="pvp-enabled"
            v-model="enabled"
            type="checkbox"
            class="form-check-input"
            role="switch"
          >
          <label class="form-check-label" for="pvp-enabled">Partidas rápidas PvP activas</label>
        </div>
        <div v-if="turningOn" class="form-check mb-2">
          <input
            id="pvp-legal"
            v-model="legalConfirmed"
            type="checkbox"
            class="form-check-input"
          >
          <label class="form-check-label" for="pvp-legal">Confirmo que se hizo la revisión legal de las partidas con dinero real entre jugadores en cada país donde opera.</label>
        </div>
        <p v-for="e in fieldErrors('legal_confirmed')" :key="e" class="text-danger small mb-1">
          {{ e }}
        </p>

        <label class="form-label mt-2" for="pvp-rake">Comisión de la casa sobre el pozo (%)</label>
        <input
          id="pvp-rake"
          v-model.number="rake"
          type="number"
          min="0"
          :max="max_rake_percent"
          step="0.5"
          class="form-control w-auto"
        >
        <div class="form-text">
          Máximo {{ max_rake_percent }} %. El jugador la ve antes de pagar.
        </div>
        <p v-for="e in fieldErrors('rake_percent')" :key="e" class="text-danger small mb-1">
          {{ e }}
        </p>
      </div>
    </div>

    <div class="card mb-3">
      <div class="card-header">
        <h5 class="card-title mb-0">
          Mesas y entradas
        </h5>
      </div>
      <div class="card-body">
        <label class="form-label" for="pvp-sizes">Jugadores por mesa (separados por coma, de 2 a 50)</label>
        <input
          id="pvp-sizes"
          v-model="sizesText"
          type="text"
          class="form-control"
          placeholder="2, 3, 5, 10"
        >
        <p v-for="e in fieldErrors('sizes')" :key="e" class="text-danger small mb-1">
          {{ e }}
        </p>

        <h6 class="mt-3">
          Entradas por moneda
        </h6>
        <div v-for="c in currencies.filter(c => entriesText[c.iso] !== undefined)" :key="c.iso" class="input-group mb-2">
          <span class="input-group-text">{{ c.iso }}</span>
          <input
            v-model="entriesText[c.iso]"
            type="text"
            class="form-control"
            :aria-label="`Entradas en ${c.iso}`"
            placeholder="1, 2, 5, 10"
          >
          <button
            type="button"
            class="btn btn-outline-danger"
            :aria-label="`Quitar ${c.iso}`"
            @click="removeCurrency(c.iso)"
          >
            Quitar
          </button>
        </div>
        <select
          v-if="unusedCurrencies.length > 0"
          class="form-select w-auto"
          aria-label="Agregar moneda"
          @change="addCurrency(($event.target as HTMLSelectElement).value); ($event.target as HTMLSelectElement).value = ''"
        >
          <option value="">
            Agregar moneda…
          </option>
          <option v-for="c in unusedCurrencies" :key="c.iso" :value="c.iso">
            {{ c.iso }} · {{ c.name }}
          </option>
        </select>
        <p v-for="e in fieldErrors('entries')" :key="e" class="text-danger small mb-1">
          {{ e }}
        </p>
      </div>
    </div>

    <div class="card mb-3">
      <div class="card-header">
        <h5 class="card-title mb-0">
          Reparto del premio por mesa
        </h5>
      </div>
      <div class="card-body">
        <p class="small text-muted">
          Porcentaje del pozo neto (después de la comisión) que cobra cada puesto, separado por coma y sumando 100. «100» = el ganador se lo lleva todo; «70, 30» = el segundo recupera algo.
        </p>
        <div v-for="size in sizes" :key="size" class="input-group mb-2">
          <span class="input-group-text">Mesa de {{ size }}</span>
          <input
            v-model="payoutsText[String(size)]"
            type="text"
            class="form-control"
            :aria-label="`Reparto de la mesa de ${size}`"
            placeholder="100"
          >
          <span class="input-group-text" :class="payoutSum(size) === 100 ? 'text-success' : 'text-danger'">Suma {{ payoutSum(size) }} %</span>
        </div>
        <p v-for="e in fieldErrors('payouts')" :key="e" class="text-danger small mb-1">
          {{ e }}
        </p>

        <table v-if="previews.length > 0" class="table table-sm mt-3">
          <caption class="small">
            Vista previa con la primera entrada ({{ previews[0].symbol }}{{ previews[0].entry }})
          </caption>
          <thead>
            <tr>
              <th>Mesa</th><th class="text-end">
                Pozo
              </th><th class="text-end">
                Comisión
              </th><th>Premios por puesto</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="p in previews" :key="p.size">
              <td>{{ p.size }} jugadores</td>
              <td class="text-end">
                {{ money(p.symbol, p.pot) }}
              </td>
              <td class="text-end">
                {{ money(p.symbol, p.rake) }}
              </td>
              <td>{{ p.prizes.map(x => `${x.rank}.º ${money(p.symbol, x.amount)}`).join(' · ') }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <div class="card mb-3">
      <div class="card-header">
        <h5 class="card-title mb-0">
          Partida
        </h5>
      </div>
      <div class="card-body row g-3">
        <div class="col-6 col-md-3">
          <label class="form-label" for="pvp-questions">Preguntas por partida</label>
          <input
            id="pvp-questions"
            v-model.number="questions"
            type="number"
            min="3"
            max="20"
            class="form-control"
          >
          <p v-for="e in fieldErrors('questions')" :key="e" class="text-danger small mb-0">
            {{ e }}
          </p>
        </div>
        <div class="col-6 col-md-3">
          <label class="form-label" for="pvp-seconds">Segundos por pregunta</label>
          <input
            id="pvp-seconds"
            v-model.number="seconds"
            type="number"
            min="5"
            max="60"
            class="form-control"
          >
          <p v-for="e in fieldErrors('seconds_per_question')" :key="e" class="text-danger small mb-0">
            {{ e }}
          </p>
        </div>
      </div>
    </div>

    <div class="d-flex gap-2 mb-4">
      <button
        type="button"
        class="btn btn-primary"
        :disabled="saving"
        @click="save"
      >
        Guardar cambios
      </button>
      <button
        v-if="has_overrides"
        type="button"
        class="btn btn-outline-secondary"
        :disabled="saving"
        @click="reset"
      >
        Volver a la configuración del servidor
      </button>
    </div>

    <div v-if="history.length > 0" class="card mb-3">
      <div class="card-header">
        <h5 class="card-title mb-0">
          Últimos cambios
        </h5>
      </div>
      <ul class="list-group list-group-flush small">
        <li v-for="h in history" :key="h.at" class="list-group-item">
          {{ h.at }} · {{ h.user ?? 'sistema' }}:
          comisión {{ h.before.rake_percent }} % → {{ h.after.rake_percent }} %,
          mesas {{ (h.before.sizes ?? []).join('/') }} → {{ (h.after.sizes ?? []).join('/') }},
          {{ h.before.enabled ? 'activo' : 'apagado' }} → {{ h.after.enabled ? 'activo' : 'apagado' }}
        </li>
      </ul>
    </div>
  </div>
</template>
