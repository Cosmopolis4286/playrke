<script setup lang="ts">
import { computed } from 'vue'

import FormInput from '@/js/Components/Common/Form/FormInput.vue'
import FormSelect from '@/js/Components/Common/Form/FormSelect.vue'
import AsyncSelect from '@/js/Components/Common/Form/AsyncSelect.vue'
import RoomCapacitySection from './RoomCapacitySection.vue'
import { searchUsers } from '@/js/composables/users/useUserSearch'
import { showToast } from '@/js/utils/toastNotify'
import { generateAccessCode, generateRoomPassword } from '../Composables/useRoomPrivateAccess'
import {
  BINGO_ROOM_INT_LIMITS,
  BINGO_ROOM_TEXT_LIMITS,
  minPlayersFloor
} from '@/js/composables/games/bingo/room/shared/bingoRoomFormSchema'

import type { BingoRoomFormData } from '@/js/types/games/bingo/room/bingo-room'
import type {
  BingoRoomAutomaticFormData,
  DayOfWeek
} from '@/js/types/games/bingo/room/automatic/bingo-room-automatic'
import { SelectOption } from '@/js/types/common/form/form'

const props = defineProps<{
  modelValue: BingoRoomFormData | BingoRoomAutomaticFormData
  errors: Record<string, any>
  automaticRoom?: boolean
  roomTypeOptions: SelectOption[]
  connectionTypeOptions: SelectOption[]
  gameModeOptions: SelectOption[]
  prizePoolTypeOptions: SelectOption[]
  jackpotTypeOptions?: SelectOption[]
  roomCommn: string | number
  jackpotPct: string | number
  percentageLimits: {
    roomCommn: { min: number; max: number }
    jackpotPct: { min: number; max: number }
  }
  /** Etiqueta del anfitrión ya asignado (para precargar el AsyncSelect al editar sin re-buscarlo). */
  hostUserLabel?: string | null
  /** Sala con ventas: tipo de bote y variante no se pueden cambiar (el backend lo rechaza). */
  lockedBySales?: boolean
}>()

const emit = defineEmits<{
  (e: 'update:modelValue', value: BingoRoomFormData | BingoRoomAutomaticFormData): void
  (e: 'update:roomCommn', value: string | number): void
  (e: 'update:jackpotPct', value: string | number): void
}>()

const GAME_VARIANT_OPTIONS: SelectOption[] = [
  { value: 'BINGO_75', label: 'Bingo 75 bolas (5×5, B·I·N·G·O)' },
  { value: 'BINGO_90', label: 'Bingo 90 bolas (3×9, líneas)' },
  { value: 'BINGO_80', label: 'Bingo 80 bolas (4×4)' },
  { value: 'BINGO_30', label: 'Speed Bingo 30 bolas (3×3)' }
]

const DRAW_PACING_OPTIONS: SelectOption[] = [
  { value: 'AUTO', label: 'Automático (el sistema canta)' },
  { value: 'HOST', label: 'En Vivo (el anfitrión/creador canta las bolas)' }
]

const START_MODE_OPTIONS: SelectOption[] = [
  { value: 'SCHEDULED', label: 'Programado' },
  { value: 'MANUAL', label: 'Manual (sin horario fijo)' }
]

const DAYS_OPTIONS: { value: DayOfWeek; label: string }[] = [
  { value: 'monday', label: 'Lunes' },
  { value: 'tuesday', label: 'Martes' },
  { value: 'wednesday', label: 'Miércoles' },
  { value: 'thursday', label: 'Jueves' },
  { value: 'friday', label: 'Viernes' },
  { value: 'saturday', label: 'Sábado' },
  { value: 'sunday', label: 'Domingo' }
]

/* ==========================================================================
   * Computed
   * ========================================================================== */

const minDate = computed(() => {
  const now = new Date()
  return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`
})

const minTime = computed(() => {
  if (props.automaticRoom) return undefined
  const todayStr = minDate.value
  if (props.modelValue.date !== todayStr) return undefined
  const min15 = new Date(Date.now() + 15 * 60 * 1000)
  return `${String(min15.getHours()).padStart(2, '0')}:${String(min15.getMinutes()).padStart(2, '0')}`
})

const isManualStart = computed(
  () => !props.automaticRoom && (props.modelValue as BingoRoomFormData).startMode === 'MANUAL'
)

/** true si el "Tipo de Sala" seleccionado tiene código PRIVATE (busca el código en roomTypeOptions, ya que roomType viaja como id). */
const isPrivateRoom = computed(() => {
  const selected = props.roomTypeOptions.find(o => String(o.value) === String(props.modelValue.roomType))
  return selected?.code === 'PRIVATE'
})

/** true si el tipo elegido es PUBLIC: solo ahí aplica el interruptor de venta cruzada. */
const isPublicRoom = computed(() => {
  const selected = props.roomTypeOptions.find(o => String(o.value) === String(props.modelValue.roomType))
  return selected?.code === 'PUBLIC'
})

/** Piso de jugadores según el modo de juego elegido (Solitario permite 1). */
const playersFloor = computed(() => {
  const code = props.gameModeOptions.find(o => String(o.value) === String((props.modelValue as any).gameMode))?.code
  return minPlayersFloor(code)
})

const hostUserInitialOption = computed(() => {
  if (!props.modelValue.hostUserId) return null
  return { value: props.modelValue.hostUserId, label: props.hostUserLabel ?? String(props.modelValue.hostUserId) }
})

/* ==========================================================================
   * Handlers
   * ========================================================================== */

function onStartModeChange(value: string | number | (string | number)[] | null): void {
  const startMode = value as 'SCHEDULED' | 'MANUAL'

  emit('update:modelValue', {
    ...props.modelValue,
    startMode,
    ...(startMode === 'MANUAL' ? { date: null, time: null } : {})
  } as BingoRoomFormData)
}

function onGenerateAccessCode(): void {
  emit('update:modelValue', { ...props.modelValue, accessCode: generateAccessCode() } as any)
}

function onGenerateRoomPassword(): void {
  emit('update:modelValue', { ...props.modelValue, roomPassword: generateRoomPassword() } as any)
}

function onHostUserNoResults(query: string): void {
  showToast(`No se encontraron usuarios para "${query}".`, 'info')
}
</script>

<template>
  <div style="display: contents">
    <!-- Horario -->
    <div class="col-12">
      <p class="mb-2" style="font-weight: 600; font-size: 0.85rem">
        <i class="fa-solid fa-calendar-days mr-1" style="opacity: 0.7" />
        Horario
      </p>
      <p class="text-muted mb-2" style="font-size: 0.78rem">
        Cuándo y cómo inicia el sorteo — programado a fecha/hora fija, o manual (el anfitrión lo activa cuando quiera).
      </p>
    </div>

    <!-- Modo de inicio (solo salas normales) -->
    <FormSelect
      v-if="!automaticRoom"
      label="Modo de Inicio"
      name="start_mode"
      :error="(errors as any).startMode"
      required
      placeholder="Selecciona modo de inicio"
      :options="START_MODE_OPTIONS"
      option-value="value"
      option-label="label"
      col="col-sm-6 col-md-4 col-lg-3"
      :model-value="(modelValue as BingoRoomFormData).startMode ?? 'SCHEDULED'"
      @update:model-value="onStartModeChange"
    />

    <!-- Fecha (solo salas normales programadas) -->
    <FormInput
      v-if="!automaticRoom && !isManualStart"
      label="Fecha"
      name="date"
      :error="errors.date"
      type="date"
      required
      :min="minDate"
      col="col-sm-6 col-md-4 col-lg-3"
      :model-value="modelValue.date"
      @update:model-value="emit('update:modelValue', { ...modelValue, date: $event })"
    />

    <!-- Días de publicación (solo salas automáticas) -->
    <FormSelect
      v-if="automaticRoom"
      label="Días de publicación"
      name="days"
      :error="(errors as any).days"
      required
      multiple
      placeholder="Seleccionar días"
      :options="DAYS_OPTIONS"
      option-value="value"
      option-label="label"
      col="col-sm-6"
      :model-value="(modelValue as BingoRoomAutomaticFormData).days ?? []"
      @update:model-value="
        emit('update:modelValue', { ...modelValue, days: $event } as BingoRoomAutomaticFormData)
      "
    />

    <!-- Hora (salas automáticas siempre; salas normales solo si están programadas) -->
    <FormInput
      v-if="!isManualStart"
      label="Hora"
      name="time"
      :error="errors.time"
      type="time"
      required
      :min="minTime"
      col="col-sm-6 col-md-4 col-lg-3"
      :model-value="modelValue.time"
      @update:model-value="emit('update:modelValue', { ...modelValue, time: $event })"
    />

    <!-- Tipo y acceso -->
    <div class="col-12">
      <hr style="margin: 0.25rem 0 0.75rem">
      <p class="mb-2" style="font-weight: 600; font-size: 0.85rem">
        <i class="fa-solid fa-door-open mr-1" style="opacity: 0.7" />
        Tipo y acceso
      </p>
      <p class="text-muted mb-2" style="font-size: 0.78rem">
        Pública (cualquiera puede entrar) o privada (requiere código + contraseña, con un anfitrión responsable).
      </p>
    </div>

    <!-- Tipo de sala -->
    <FormSelect
      label="Tipo de Sala"
      name="room_type"
      :error="errors.roomType"
      required
      placeholder="Selecciona tipo"
      :options="roomTypeOptions"
      option-value="value"
      option-label="label"
      col="col-sm-6 col-md-4 col-lg-3"
      :model-value="modelValue.roomType"
      @update:model-value="emit('update:modelValue', { ...modelValue, roomType: $event })"
    />

    <!-- Sala pública: ¿otras redes de venta pueden venderla? (no aplica a salas automáticas) -->
    <div v-if="isPublicRoom && !automaticRoom" class="col-12 mb-2">
      <div class="custom-control custom-switch" style="padding-left: 2.25rem">
        <input
          id="allow_network_sales"
          name="allow_network_sales"
          type="checkbox"
          class="custom-control-input"
          :checked="(modelValue as any).allowNetworkSales ?? true"
          @change="emit('update:modelValue', { ...modelValue, allowNetworkSales: ($event.target as HTMLInputElement).checked } as any)"
        >
        <label class="custom-control-label" for="allow_network_sales" style="font-weight: 500">
          Otras redes de venta pueden vender esta sala
        </label>
      </div>
      <small class="text-muted d-block" style="padding-left: 2.25rem">
        {{ (modelValue as any).allowNetworkSales === false
          ? 'Solo tus vendedores la venden. Los jugadores registrados la siguen viendo y comprando igual.'
          : 'Vendedores de otras comercializadoras también pueden venderla (venta cruzada).' }}
      </small>
    </div>

    <!-- Configuración de sala privada (solo si Tipo de Sala = Privada) -->
    <template v-if="isPrivateRoom">
      <FormInput
        label="Código de Acceso"
        name="access_code"
        :error="(errors as any).accessCode"
        required
        placeholder="Ej. FAMILIA2026"
        :minlength="BINGO_ROOM_TEXT_LIMITS.accessCode.min"
        :maxlength="BINGO_ROOM_TEXT_LIMITS.accessCode.max"
        :hint="`Entre ${BINGO_ROOM_TEXT_LIMITS.accessCode.min} y ${BINGO_ROOM_TEXT_LIMITS.accessCode.max} caracteres.`"
        col="col-sm-6 col-md-4 col-lg-3"
        input-group
        :model-value="(modelValue as any).accessCode ?? null"
        @update:model-value="emit('update:modelValue', { ...modelValue, accessCode: $event } as any)"
      >
        <template #append>
          <button
            type="button"
            class="btn btn-outline-secondary"
            title="Generar código automáticamente"
            @click="onGenerateAccessCode"
          >
            <i class="fa-solid fa-dice" />
          </button>
        </template>
      </FormInput>

      <FormInput
        label="Contraseña"
        name="room_password"
        :error="(errors as any).roomPassword"
        :required="!automaticRoom"
        type="password"
        :placeholder="props.modelValue.hostUserId ? 'Dejar en blanco para no cambiar' : 'Contraseña de acceso'"
        :minlength="BINGO_ROOM_TEXT_LIMITS.roomPassword.min"
        :maxlength="BINGO_ROOM_TEXT_LIMITS.roomPassword.max"
        :hint="`Mínimo ${BINGO_ROOM_TEXT_LIMITS.roomPassword.min} caracteres.`"
        col="col-sm-6 col-md-4 col-lg-3"
        input-group
        :model-value="(modelValue as any).roomPassword ?? null"
        @update:model-value="emit('update:modelValue', { ...modelValue, roomPassword: $event } as any)"
      >
        <template #append>
          <button
            type="button"
            class="btn btn-outline-secondary"
            title="Generar contraseña automáticamente"
            @click="onGenerateRoomPassword"
          >
            <i class="fa-solid fa-key" />
          </button>
        </template>
      </FormInput>

      <AsyncSelect
        label="Anfitrión"
        name="host_user_id"
        :error="(errors as any).hostUserId"
        required
        placeholder="Buscar usuario..."
        col="col-sm-6 col-md-4 col-lg-3"
        :search="searchUsers"
        :initial-option="hostUserInitialOption"
        :model-value="(modelValue as any).hostUserId ?? null"
        @update:model-value="emit('update:modelValue', { ...modelValue, hostUserId: $event } as any)"
        @no-results="onHostUserNoResults"
      />
    </template>

    <!-- Capacidad de la sala: min/máx cartones, min/máx jugadores -->
    <div class="col-12">
      <hr style="margin: 0.25rem 0 0.75rem">
      <p class="mb-2" style="font-weight: 600; font-size: 0.85rem">
        <i class="fa-solid fa-gauge-high mr-1" style="opacity: 0.7" />
        Capacidad de la sala
      </p>
      <p class="text-muted mb-2" style="font-size: 0.78rem">
        Cuántos jugadores y cartones necesita la sala para sortearse, y sus topes.
      </p>
    </div>
    <RoomCapacitySection
      :model-value="modelValue as BingoRoomFormData"
      :errors="errors"
      :players-floor="playersFloor"
      @update:model-value="emit('update:modelValue', $event as any)"
    />

    <!-- Configuración general -->
    <div class="col-12">
      <hr style="margin: 0.25rem 0 0.75rem">
      <p class="mb-2" style="font-weight: 600; font-size: 0.85rem">
        <i class="fa-solid fa-sliders mr-1" style="opacity: 0.7" />
        Configuración general
      </p>
      <p class="text-muted mb-2" style="font-size: 0.78rem">
        Conexión, modo y variante de juego, tipo de bote, comisiones y tiempo entre fichas.
      </p>
    </div>

    <!-- Tipo de Conexión -->
    <FormSelect
      id="connection-type"
      label="Tipo de Conexión"
      name="connection_type"
      :error="errors.connectionType"
      required
      placeholder="Selecciona tipo de conexión"
      :options="connectionTypeOptions"
      option-value="value"
      option-label="label"
      col="col-sm-6 col-md-4 col-lg-3"
      :model-value="modelValue.connectionType"
      @update:model-value="emit('update:modelValue', { ...modelValue, connectionType: $event })"
    />

    <!-- Modo de Juego (Solitario, Múltiple, Ranking...) -->
    <FormSelect
      label="Modo de Juego"
      name="game_mode"
      :error="(errors as any).gameMode"
      required
      placeholder="Selecciona modo de juego"
      :options="gameModeOptions"
      option-value="value"
      option-label="label"
      col="col-sm-6 col-md-4 col-lg-3"
      :model-value="(modelValue as any).gameMode ?? null"
      @update:model-value="emit('update:modelValue', { ...modelValue, gameMode: $event } as any)"
    />

    <!-- Variante de Bingo -->
    <FormSelect
      label="Variante de Bingo"
      name="game_variant"
      :error="(errors as any).gameVariant"
      :disabled="lockedBySales"
      required
      placeholder="Selecciona variante"
      :options="GAME_VARIANT_OPTIONS"
      option-value="value"
      option-label="label"
      col="col-sm-6 col-md-4 col-lg-3"
      :model-value="(modelValue as any).gameVariant ?? 'BINGO_75'"
      @update:model-value="emit('update:modelValue', { ...modelValue, gameVariant: $event } as any)"
    />

    <!-- Modo de sorteo: automático o En Vivo (presentador) -->
    <FormSelect
      label="Sorteo"
      name="draw_pacing"
      :error="(errors as any).drawPacing"
      :disabled="lockedBySales"
      :options="DRAW_PACING_OPTIONS"
      option-value="value"
      option-label="label"
      col="col-sm-6 col-md-4 col-lg-3"
      :model-value="(modelValue as any).drawPacing ?? 'AUTO'"
      @update:model-value="emit('update:modelValue', { ...modelValue, drawPacing: $event } as any)"
    />

    <!-- Transmisión del presentador (solo En Vivo) -->
    <FormInput
      v-if="(modelValue as any).drawPacing === 'HOST'"
      label="Transmisión (YouTube, Twitch o Vimeo)"
      name="live_stream_url"
      :error="(errors as any).liveStreamUrl"
      placeholder="https://www.youtube.com/watch?v=..."
      col="col-sm-6 col-md-8 col-lg-6"
      :model-value="(modelValue as any).liveStreamUrl ?? ''"
      @update:model-value="emit('update:modelValue', { ...modelValue, liveStreamUrl: $event } as any)"
    />

    <!-- Tipo Bote -->
    <FormSelect
      label="Tipo Bote"
      name="prize_pool_type"
      :error="errors.prizePoolType"
      :disabled="lockedBySales"
      required
      placeholder="Selecciona tipo bote"
      :options="prizePoolTypeOptions"
      option-value="value"
      option-label="label"
      col="col-sm-6 col-md-4 col-lg-3"
      :model-value="modelValue.prizePoolType"
      @update:model-value="emit('update:modelValue', { ...modelValue, prizePoolType: $event })"
    />

    <!-- %Sala -->
    <FormInput
      id="room-commn"
      label="%Sala"
      name="room_commission"
      :error="errors.roomCommn"
      :hint="`% del bote que se queda la casa como comisión (${percentageLimits.roomCommn.min} a ${percentageLimits.roomCommn.max}).`"
      type="number"
      required
      :step="0.05"
      :min="percentageLimits.roomCommn.min"
      :max="percentageLimits.roomCommn.max"
      col="col-sm-6 col-md-4 col-lg-3"
      :model-value="roomCommn"
      @update:model-value="emit('update:roomCommn', $event)"
    />

    <!-- Tiempo Ficha -->
    <FormInput
      label="Tiempo Ficha"
      name="time_chip"
      :error="errors.timeChip"
      :hint="`Segundos entre cada ficha cantada (${BINGO_ROOM_INT_LIMITS.timeChip.min} a ${BINGO_ROOM_INT_LIMITS.timeChip.max}).`"
      type="number"
      integer
      required
      :step="1"
      :min="BINGO_ROOM_INT_LIMITS.timeChip.min"
      :max="BINGO_ROOM_INT_LIMITS.timeChip.max"
      col="col-sm-6 col-md-4 col-lg-3"
      input-group
      :model-value="modelValue.timeChip"
      @update:model-value="emit('update:modelValue', { ...modelValue, timeChip: $event })"
    >
      <template #append>
        <span class="input-group-text">SEG</span>
      </template>
    </FormInput>

    <!-- Pausa entre rondas (opcional): vacío = valor global de la plataforma -->
    <FormInput
      label="Pausa entre rondas"
      name="round_pause_seconds"
      :error="(errors as any).roundPauseSeconds"
      :hint="`Segundos de espera antes de la siguiente ronda (${BINGO_ROOM_INT_LIMITS.roundPauseSeconds.min} a ${BINGO_ROOM_INT_LIMITS.roundPauseSeconds.max}). Vacío = valor por defecto.`"
      type="number"
      integer
      :step="1"
      :min="BINGO_ROOM_INT_LIMITS.roundPauseSeconds.min"
      :max="BINGO_ROOM_INT_LIMITS.roundPauseSeconds.max"
      col="col-sm-6 col-md-4 col-lg-3"
      input-group
      :model-value="modelValue.roundPauseSeconds"
      @update:model-value="emit('update:modelValue', { ...modelValue, roundPauseSeconds: $event === '' ? null : $event })"
    >
      <template #append>
        <span class="input-group-text">SEG</span>
      </template>
    </FormInput>

    <!-- Jackpot: a cuál pozo va el %Jackpot configurado abajo. Va primero
         porque %Jackpot depende de que este tenga un valor seleccionado. -->
    <FormSelect
      label="Jackpot"
      name="jackpot_type"
      :error="(errors as any).jackpotType"
      placeholder="Sin jackpot (opcional)"
      :options="jackpotTypeOptions ?? []"
      option-value="value"
      option-label="label"
      col="col-sm-6 col-md-4 col-lg-3"
      :model-value="(modelValue as any).jackpotType ?? null"
      @update:model-value="
        emit('update:modelValue', { ...modelValue, jackpotType: $event } as any);
        if (!$event) emit('update:jackpotPct', '')
      "
    />

    <!-- %Jackpot: deshabilitado hasta elegir un tipo de jackpot arriba, ya que
         el % no tiene sentido sin saber a qué pozo se destina. -->
    <FormInput
      id="jackpot-pct"
      label="%Jackpot"
      name="jackpot_pct"
      :error="(errors as any).jackpotPct"
      :hint="(modelValue as any).jackpotType ? `% del bote destinado al jackpot (${percentageLimits.jackpotPct.min} a ${percentageLimits.jackpotPct.max}).` : 'Elige primero un tipo de Jackpot para poder configurar el %.'"
      :required="!!(modelValue as any).jackpotType"
      type="number"
      :disabled="!(modelValue as any).jackpotType"
      :step="0.5"
      :min="percentageLimits.jackpotPct.min"
      :max="percentageLimits.jackpotPct.max"
      :placeholder="(modelValue as any).jackpotType ? `Ej: ${percentageLimits.jackpotPct.min}` : 'Sin jackpot'"
      col="col-sm-6 col-md-4 col-lg-3"
      :model-value="jackpotPct"
      @update:model-value="emit('update:jackpotPct', $event)"
    />

    <!-- Días de Anticipación de Ventas (solo salas automáticas) -->
    <FormInput
      v-if="automaticRoom"
      label="Días de Anticipación"
      name="sales_start_offset_days"
      :error="(errors as any).salesStartOffsetDays"
      hint="Días antes del sorteo en que la sala se publica y empieza a vender."
      type="number"
      integer
      placeholder="Mismo día"
      :step="1"
      :min="BINGO_ROOM_INT_LIMITS.salesStartOffsetDays.min"
      :max="BINGO_ROOM_INT_LIMITS.salesStartOffsetDays.max"
      col="col-sm-6 col-md-4 col-lg-3"
      input-group
      :model-value="(modelValue as BingoRoomAutomaticFormData).salesStartOffsetDays ?? null"
      @update:model-value="
        emit('update:modelValue', {
          ...modelValue,
          salesStartOffsetDays: $event === '' || $event === null ? null : Number($event)
        } as BingoRoomAutomaticFormData)
      "
    >
      <template #append>
        <span class="input-group-text" title="La sala se publica este número de días antes de que inicie el juego">DÍAS</span>
      </template>
    </FormInput>
  </div>
</template>
