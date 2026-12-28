<script setup lang="ts">
import Breadcrumb from '@js/Components/Common/Breadcrumb/Breadcrumb.vue'
import { crumbs } from '@js/Components/Common/Breadcrumb/breadcrumbs'
import { Head, useForm, Link } from '@inertiajs/vue3'
import { computed, watch } from 'vue'
import { getRoute } from '@js/routes/triviaRoutes'
import { utcToLocalInput, localInputToUtc } from '@js/composables/useTimezone'
import { useTriviaFeeByCurrency, initFeeByCurrencyFromRoom } from '@js/composables/games/trivia/admin/useTriviaFeeByCurrency'
import { useTriviaPrizeCoverage } from '@js/composables/games/trivia/admin/useTriviaPrizeCoverage'
import { useTriviaPrizePayouts, initPrizePayoutsFromRoom, type PrizePayout } from '@js/composables/games/trivia/admin/useTriviaPrizePayouts'
import { useTriviaPrizeRules } from '@js/composables/games/trivia/admin/useTriviaPrizeRules'
import { useTriviaRoomEditValidation } from '@js/composables/games/trivia/admin/useTriviaRoomEditValidation'
import FeeByCurrencyEditor from '@js/Components/games/Trivia/Admin/RoomForm/FeeByCurrencyEditor.vue'
import PrizeConfigSection from '@js/Components/games/Trivia/Admin/RoomForm/PrizeConfigSection.vue'
import RulesetField from '@js/Components/games/Trivia/Admin/RoomForm/RulesetField.vue'
import RoomVisibilityField from '@js/Components/games/Trivia/Admin/RoomForm/RoomVisibilityField.vue'
import ScheduledAtField from '@js/Components/games/Trivia/Admin/RoomForm/ScheduledAtField.vue'

interface Currency { id: string; symbol: string; name: string; iso_code: string }

const props = defineProps({
  room: Object,
  categories: Array as () => string[],
  currencies: { type: Array as () => Currency[], default: () => [] },
  battleEnabled: { type: Boolean, default: false },
  enrolledPlayers: { type: Number, default: 0 },
  errors: Object
})

const { feeByCurrency, toggleCurrency, getCurrencyById, setFee } =
  useTriviaFeeByCurrency(() => props.currencies, initFeeByCurrencyFromRoom(props.room))

const { prizePayouts, addPrizePayout, removePrizePayout } =
  useTriviaPrizePayouts(initPrizePayoutsFromRoom(props.room))

// Una sala que ya era privada conserva su código al guardar.
const wasPrivate = (props.room as Record<string, any>).visibility === 'private'

const form = useForm({
  visibility: (wasPrivate ? 'private' : 'public') as 'public' | 'private',
  ruleset: ((props.room as Record<string, any>).ruleset ?? 'classic') as 'classic' | 'battle',
  title: props.room.title,
  description: props.room.description || '',
  category: props.room.category || '',
  max_players: props.room.max_players,
  entry_fee: Number(props.room.entry_fee ?? 0),
  entry_currency_id: props.room.entry_currency_id ?? '',
  prize_type: (props.room.prize_type ?? 'accumulated') as 'accumulated' | 'fixed',
  prize_amount: Number(props.room.prize_amount ?? 0),
  prize_currency_id: props.room.prize_currency_id ?? '',
  prize_model: (props.room.prize_model ?? 'guaranteed') as 'guaranteed' | 'pool',
  sponsor_prize: Number(props.room.sponsor_prize ?? 0),
  platform_rake_percent: Number(props.room.platform_rake_percent ?? 0),
  scheduled_at: utcToLocalInput(props.room.scheduled_at),
  settings: props.room.settings || {},
  fee_by_currency: {} as Record<string, number>,
  prize_payouts: null as PrizePayout[] | null
})

// Aviso (no bloquea): cuánto cubren las entradas del premio garantizado.
const prizeCoverageNotice = useTriviaPrizeCoverage(form)

// Battle es siempre gratuita: al elegirla se limpian entrada, premio y patrocinio.
watch(() => form.ruleset, (ruleset) => {
  if (ruleset !== 'battle') return
  form.entry_fee = 0
  form.prize_amount = 0
  form.sponsor_prize = 0
  form.platform_rake_percent = 0
  form.prize_model = 'guaranteed'
  feeByCurrency.value = {}
})

const isEditable = computed(() => props.room.status === 'waiting')

const { minScheduledAt, scheduledAtError, sponsorPrizeError, platformRakeError, prizePayoutsError } =
  useTriviaPrizeRules(form, prizePayouts)

const { titleError, descriptionError, maxPlayersError, feeByCurrencyError, prizeCurrencyError, prizeAmountError } =
  useTriviaRoomEditValidation(form, feeByCurrency, getCurrencyById)

const hasClientErrors = computed(() =>
  Boolean(
    titleError.value ||
      descriptionError.value ||
      maxPlayersError.value ||
      scheduledAtError.value ||
      feeByCurrencyError.value ||
      prizeCurrencyError.value ||
      prizeAmountError.value ||
      sponsorPrizeError.value ||
      platformRakeError.value ||
      prizePayoutsError.value
  )
)

const submit = () => {
  if (!isEditable.value || hasClientErrors.value) return

  form.transform((data) => ({
    ...data,
    scheduled_at: localInputToUtc(data.scheduled_at),
    fee_by_currency: feeByCurrency.value,
    prize_payouts: data.prize_model === 'pool' ? prizePayouts.value : null
  }))

  form.put(getRoute('roomsUpdate', { id: props.room.id }), {
    preserveScroll: true
  })
}
</script>

<template>
  <Head title="Editar Sala - Trivia" />

  <div class="py-6">
    <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8">
      <Breadcrumb class="mb-2" :items="crumbs('Trivia', { label: 'Salas', route: getRoute('roomsIndex') }, 'Editar sala')" />
      <!-- Header -->
      <div class="mb-6">
        <h1 class="text-2xl font-bold re-text">
          ✏️ Editar Sala
        </h1>
        <p class="text-sm re-text-muted mt-1">
          Código: <code class="px-2 py-1 re-code rounded">{{ room.code }}</code>
        </p>
      </div>

      <!-- Alerta si no es editable -->
      <div v-if="!isEditable" class="mb-6 p-4 bg-yellow-50 dark:bg-yellow-900/20 border border-yellow-200 dark:border-yellow-800 rounded-lg flex items-start gap-3">
        <span class="text-xl leading-none">⚠️</span>
        <div>
          <p class="text-sm font-medium text-yellow-800 dark:text-yellow-300">
            Esta sala no se puede editar
          </p>
          <p class="text-sm text-yellow-700 dark:text-yellow-400 mt-0.5">
            Sólo es posible modificar salas en estado <strong>"esperando"</strong>. El estado actual es
            <strong>"{{ room.status }}"</strong>, por lo que todos los campos están bloqueados.
          </p>
        </div>
      </div>

      <!-- Resumen de errores del servidor -->
      <div v-if="Object.keys(form.errors).length > 0" class="mb-6 p-4 bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800 rounded-lg">
        <p class="text-sm font-medium text-red-800 dark:text-red-300 mb-1">
          Revisa los siguientes campos antes de guardar:
        </p>
        <ul class="list-disc list-inside text-sm text-red-700 dark:text-red-400 space-y-0.5">
          <li v-for="(message, field) in form.errors" :key="field">
            {{ message }}
          </li>
        </ul>
      </div>

      <!-- Form -->
      <form class="re-card shadow-sm rounded-lg overflow-hidden" @submit.prevent="submit">
        <fieldset :disabled="!isEditable" class="contents">
          <div class="p-6 space-y-6">
            <!-- Título -->
            <div>
              <label class="block text-sm font-medium re-text-secondary">
                Título <span class="text-red-500">*</span>
              </label>
              <input
                v-model="form.title"
                type="text"
                required
                maxlength="255"
                :aria-invalid="Boolean(titleError || form.errors.title)"
                class="re-input mt-1 block w-full rounded-md focus:ring-indigo-500 sm:text-sm disabled:opacity-50 disabled:cursor-not-allowed"
                :class="(titleError || form.errors.title) ? 'border-red-300 dark:border-red-700 focus:border-red-500' : 're-input-border focus:border-indigo-500'"
              >
              <p v-if="titleError" class="mt-1 text-sm text-red-600">
                {{ titleError }}
              </p>
              <p v-else-if="form.errors.title" class="mt-1 text-sm text-red-600">
                {{ form.errors.title }}
              </p>
            </div>

            <!-- Descripción -->
            <div>
              <label class="block text-sm font-medium re-text-secondary">
                Descripción
              </label>
              <textarea
                v-model="form.description"
                rows="3"
                maxlength="1000"
                :aria-invalid="Boolean(descriptionError || form.errors.description)"
                class="re-input mt-1 block w-full rounded-md focus:ring-indigo-500 sm:text-sm disabled:opacity-50 disabled:cursor-not-allowed"
                :class="(descriptionError || form.errors.description) ? 'border-red-300 dark:border-red-700 focus:border-red-500' : 're-input-border focus:border-indigo-500'"
              />
              <div class="mt-1 flex items-center justify-between">
                <p v-if="descriptionError" class="text-sm text-red-600">
                  {{ descriptionError }}
                </p>
                <p v-else-if="form.errors.description" class="text-sm text-red-600">
                  {{ form.errors.description }}
                </p>
                <span v-else />
                <span class="text-xs re-text-faint">{{ (form.description || '').length }}/1000</span>
              </div>
            </div>

            <!-- Categoría -->
            <div>
              <label class="block text-sm font-medium re-text-secondary">
                Categoría
              </label>
              <input
                v-model="form.category"
                type="text"
                list="category-list-edit"
                maxlength="50"
                :aria-invalid="Boolean(form.errors.category)"
                class="re-input mt-1 block w-full rounded-md focus:ring-indigo-500 sm:text-sm disabled:opacity-50 disabled:cursor-not-allowed"
                :class="form.errors.category ? 'border-red-300 dark:border-red-700 focus:border-red-500' : 're-input-border focus:border-indigo-500'"
                placeholder="Ej: Ciencias, Historia, Deportes..."
              >
              <datalist id="category-list-edit">
                <option v-for="cat in categories" :key="cat" :value="cat" />
              </datalist>
              <p v-if="form.errors.category" class="mt-1 text-sm text-red-600">
                {{ form.errors.category }}
              </p>
            </div>

            <div v-if="enrolledPlayers > 0" class="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-800 dark:border-amber-700 dark:bg-amber-900/20 dark:text-amber-200">
              Ya hay {{ enrolledPlayers }} jugador(es) inscrito(s). Para no cambiarles lo que aceptaron al pagar,
              no se puede modificar la cuota, la moneda, el modelo ni el reparto del premio, los equipos ni las reglas;
              sí puedes subir el premio, bajar la comisión o ampliar el máximo de jugadores.
              Si necesitas otro cambio, cierra la sala (se reembolsa a todos) y crea una nueva.
            </div>

            <RoomVisibilityField v-model="form.visibility" :changes-code="!wasPrivate" />

            <RulesetField v-model="form.ruleset" :battle-available="battleEnabled || form.ruleset === 'battle'" :error="form.errors.ruleset" />

            <!-- Max Players -->
            <div>
              <label class="block text-sm font-medium re-text-secondary">
                Máximo de Jugadores <span class="text-red-500">*</span>
              </label>
              <input
                v-model.number="form.max_players"
                type="number"
                required
                min="2"
                max="500"
                step="1"
                :aria-invalid="Boolean(maxPlayersError || form.errors.max_players)"
                class="re-input mt-1 block w-full rounded-md focus:ring-indigo-500 sm:text-sm disabled:opacity-50 disabled:cursor-not-allowed"
                :class="(maxPlayersError || form.errors.max_players) ? 'border-red-300 dark:border-red-700 focus:border-red-500' : 're-input-border focus:border-indigo-500'"
              >
              <p v-if="maxPlayersError" class="mt-1 text-sm text-red-600">
                {{ maxPlayersError }}
              </p>
              <p v-else-if="form.errors.max_players" class="mt-1 text-sm text-red-600">
                {{ form.errors.max_players }}
              </p>
              <p v-else class="mt-1 text-xs re-text-faint">
                Entre 2 y 500 jugadores. Jugadores actuales: {{ room.current_players ?? 0 }}.
              </p>
            </div>

            <!-- Battle es gratuita: sin entrada, premio ni patrocinio -->
            <template v-if="form.ruleset !== 'battle'">
              <!-- Entrada y Premio -->
              <div class="re-border-t pt-6">
                <h3 class="text-lg font-medium re-text mb-1">
                  💳 Entrada y Premio
                </h3>
                <p class="text-xs re-text-muted mb-4">
                  Selecciona las monedas aceptadas y el precio de entrada en cada una. Deja vacío para sala gratuita.
                </p>

                <div class="space-y-4">
                  <FeeByCurrencyEditor
                    :currencies="currencies"
                    :fee-by-currency="feeByCurrency"
                    :get-currency-by-id="getCurrencyById"
                    :error="feeByCurrencyError || form.errors.fee_by_currency"
                    :disabled="!isEditable"
                    @toggle="toggleCurrency"
                    @update:fee="setFee"
                  />

                  <!-- Premio -->
                  <div class="pt-2">
                    <label class="block text-sm font-medium re-text-secondary mb-1">
                      Premio
                    </label>
                    <div class="flex gap-2">
                      <input
                        v-model.number="form.prize_amount"
                        type="number"
                        min="0"
                        step="0.01"
                        :aria-invalid="Boolean(prizeAmountError || form.errors.prize_amount)"
                        class="re-input block w-28 rounded-md focus:ring-indigo-500 sm:text-sm disabled:opacity-50 disabled:cursor-not-allowed"
                        :class="(prizeAmountError || form.errors.prize_amount) ? 'border-red-300 dark:border-red-700 focus:border-red-500' : 're-input-border focus:border-indigo-500'"
                        placeholder="0"
                      >
                      <select
                        v-model="form.prize_currency_id"
                        :aria-invalid="Boolean(prizeCurrencyError || form.errors.prize_currency_id)"
                        class="re-input block flex-1 rounded-md focus:ring-indigo-500 sm:text-sm disabled:opacity-50 disabled:cursor-not-allowed"
                        :class="(prizeCurrencyError || form.errors.prize_currency_id) ? 'border-red-300 dark:border-red-700 focus:border-red-500' : 're-input-border focus:border-indigo-500'"
                      >
                        <option value="">
                          — Sin moneda —
                        </option>
                        <option v-for="c in currencies" :key="c.id" :value="c.id">
                          {{ c.symbol }} — {{ c.name }}
                        </option>
                      </select>
                    </div>
                    <p v-if="prizeAmountError" class="mt-1 text-sm text-red-600">
                      {{ prizeAmountError }}
                    </p>
                    <p v-else-if="form.errors.prize_amount" class="mt-1 text-sm text-red-600">
                      {{ form.errors.prize_amount }}
                    </p>
                    <p v-if="prizeCurrencyError" class="mt-1 text-sm text-red-600">
                      {{ prizeCurrencyError }}
                    </p>
                    <p v-else-if="form.errors.prize_currency_id" class="mt-1 text-sm text-red-600">
                      {{ form.errors.prize_currency_id }}
                    </p>
                    <div class="mt-2 flex gap-4 text-sm">
                      <label class="flex items-center gap-1.5 cursor-pointer">
                        <input
                          v-model="form.prize_type"
                          type="radio"
                          value="accumulated"
                          class="text-indigo-600"
                        >
                        <span class="re-text-secondary">Acumulado</span>
                      </label>
                      <label class="flex items-center gap-1.5 cursor-pointer">
                        <input
                          v-model="form.prize_type"
                          type="radio"
                          value="fixed"
                          class="text-indigo-600"
                        >
                        <span class="re-text-secondary">Fijo</span>
                      </label>
                    </div>
                    <p class="mt-1.5 text-xs re-text-faint">
                      <strong>Acumulado:</strong> el premio crece con las entradas pagadas. <strong>Fijo:</strong> se reparte un monto fijo definido aquí.
                    </p>
                  </div>
                </div>
              </div>

              <PrizeConfigSection
                :prize-model="form.prize_model"
                :coverage="prizeCoverageNotice"
                :sponsor-prize="form.sponsor_prize"
                :platform-rake-percent="form.platform_rake_percent"
                :prize-payouts="prizePayouts"
                :sponsor-prize-error="sponsorPrizeError"
                :sponsor-prize-server-error="form.errors.sponsor_prize"
                :platform-rake-error="platformRakeError"
                :platform-rake-server-error="form.errors.platform_rake_percent"
                :prize-payouts-error="prizePayoutsError"
                :prize-payouts-server-error="form.errors.prize_payouts"
                :disabled="!isEditable"
                @update:prize-model="form.prize_model = $event"
                @update:sponsor-prize="form.sponsor_prize = $event"
                @update:platform-rake-percent="form.platform_rake_percent = $event"
                @add-payout="addPrizePayout"
                @remove-payout="removePrizePayout"
              />
            </template>

            <ScheduledAtField
              :model-value="form.scheduled_at"
              :min="minScheduledAt"
              :error="scheduledAtError"
              :server-error="form.errors.scheduled_at"
              :disabled="!isEditable"
              show-clear-button
              @update:model-value="form.scheduled_at = $event"
            />

            <!-- Info de sólo lectura -->
            <div class="re-border-t pt-6">
              <h3 class="text-sm font-medium re-text-muted uppercase mb-4">
                Información del Sistema (No editable)
              </h3>
              <div class="grid grid-cols-2 gap-4 text-sm">
                <div>
                  <span class="re-text-muted">Estado:</span>
                  <span class="ml-2 font-medium re-text">{{ room.status }}</span>
                </div>
                <div>
                  <span class="re-text-muted">Preguntas:</span>
                  <span class="ml-2 font-medium re-text">{{ room.question_count }}</span>
                </div>
                <div>
                  <span class="re-text-muted">Tiempo/Pregunta:</span>
                  <span class="ml-2 font-medium re-text">{{ room.time_per_question }}s</span>
                </div>
                <div>
                  <span class="re-text-muted">Creada:</span>
                  <span class="ml-2 font-medium re-text">{{ new Date(room.created_at).toLocaleDateString() }}</span>
                </div>
                <div v-if="room.scheduled_at">
                  <span class="re-text-muted">Inicio Programado:</span>
                  <span class="ml-2 font-medium re-text">{{ new Date(room.scheduled_at).toLocaleString() }}</span>
                </div>
              </div>
            </div>
          </div>
        </fieldset>

        <!-- Footer -->
        <div class="re-footer px-6 py-4 flex items-center justify-end gap-3">
          <Link
            :href="getRoute('roomsIndex')"
            class="re-text-secondary px-4 py-2 text-sm font-medium hover:opacity-80"
          >
            Cancelar
          </Link>
          <button
            v-if="isEditable"
            type="submit"
            :disabled="form.processing || hasClientErrors"
            :title="hasClientErrors ? 'Corrige los errores señalados antes de guardar' : ''"
            class="inline-flex items-center px-4 py-2 bg-blue-600 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-blue-700 focus:bg-blue-700 active:bg-blue-900 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 transition ease-in-out duration-150 disabled:opacity-50 disabled:cursor-not-allowed"
          >
            <svg
              v-if="form.processing"
              class="animate-spin -ml-1 mr-2 h-4 w-4 text-white"
              fill="none"
              viewBox="0 0 24 24"
            >
              <circle
                class="opacity-25"
                cx="12"
                cy="12"
                r="10"
                stroke="currentColor"
                stroke-width="4"
              />
              <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z" />
            </svg>
            <span v-if="form.processing">Guardando...</span>
            <span v-else>Guardar Cambios</span>
          </button>
        </div>
      </form>
    </div>
  </div>
</template>

<style scoped>
.re-text { color: var(--ds-text); }
.re-text-secondary { color: var(--ds-text-2); }
.re-text-muted { color: var(--ds-text-muted); }
.re-text-faint { color: var(--ds-text-muted); }
.re-card { background: var(--ds-surface); }
.re-input { background: var(--ds-surface); color: var(--ds-text-2); }
.re-input-border { border: 1px solid var(--ds-border); }
.re-code { background: var(--ds-surface-2); }
.re-border-t { border-top: 1px solid var(--ds-border); }
.re-footer { background: var(--ds-surface-2); }
</style>
