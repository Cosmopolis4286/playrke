<script setup lang="ts">
import Breadcrumb from '@js/Components/Common/Breadcrumb/Breadcrumb.vue'
import { crumbs } from '@js/Components/Common/Breadcrumb/breadcrumbs'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import axios from 'axios'
import { getRoute } from '@js/routes/triviaRoutes'
import { onMounted, onUnmounted, ref } from 'vue'
import { showToast } from '@js/utils/toast'
import RoomInvitePanel from '@js/Components/games/Trivia/Admin/RoomInvitePanel.vue'
import { TRIVIA_DISPUTE_REASONS } from '@js/types/games/trivia/metrics'

interface RoomShowPlayer {
  player_id: string
  nickname: string
  status: string
  joined_at: number | null
}

interface RoomWinner {
  id: string
  userId: string
  name: string
  finalRank: number
  prizeWon: number
  prizeStatus: string
}

const props = defineProps<{
  room: Record<string, any>
  roomState: Record<string, any>
  players: RoomShowPlayer[]
  playerCount: number
  winners: RoomWinner[]
  /** Enlace y código de invitación; solo existe en salas privadas. */
  invite: { code: string; url: string } | null
}>()

const disputeForm = useForm({ reason: '', reason_code: 'other' })
const disputingWinnerId = ref<string | null>(null)
const startingRoom = ref(false)

async function startRoom() {
  if (startingRoom.value || props.room.status !== 'waiting') return
  startingRoom.value = true
  try {
    const { data } = await axios.post(`/trivia-game/room/${props.room.id}/start`)
    if (!data?.success || !data?.game_id) {
      throw new Error(data?.message || 'No se pudo iniciar la partida.')
    }
    window.location.href = `/trivia/play/${data.game_id}`
  } catch (error: any) {
    showToast(error?.response?.data?.message || error?.message || 'No se pudo iniciar la partida.', 'error')
  } finally {
    startingRoom.value = false
  }
}

function openDispute(winnerId: string) {
  disputingWinnerId.value = winnerId
  disputeForm.reset()
}

function submitDispute(winnerId: string) {
  disputeForm.post(getRoute('participantsDispute', { roomId: props.room.id, participantId: winnerId }), {
    preserveScroll: true,
    onSuccess: () => {
      disputingWinnerId.value = null
      showToast('Premio revertido correctamente.', 'success')
    },
    onError: () => showToast('No se pudo revertir el premio.', 'error')
  })
}

const prizeStatusLabel: Record<string, string> = {
  waiting: 'Esperando', processing: 'Procesando', claimed: 'Reclamado',
  cancelled: 'Cancelado', suspended: 'Suspendido', disputed: 'En disputa'
}
const prizeStatusColor: Record<string, string> = {
  waiting: 'bg-gray-100 text-gray-800', processing: 'bg-blue-100 text-blue-800',
  claimed: 'bg-green-100 text-green-800', cancelled: 'bg-gray-100 text-gray-800',
  suspended: 'bg-orange-100 text-orange-800', disputed: 'bg-red-100 text-red-800'
}

// Auto-refresh cada 5 segundos para ver jugadores en tiempo real
let refreshInterval: ReturnType<typeof setInterval> | null = null

onMounted(() => {
  refreshInterval = setInterval(() => {
    router.reload({ only: ['players', 'playerCount', 'roomState'] })
  }, 5000)
})

onUnmounted(() => {
  if (refreshInterval) clearInterval(refreshInterval)
})

// Estado colores
const getStatusColor = (status: string) => {
  const colors: Record<string, string> = {
    waiting: 'bg-yellow-100 text-yellow-800',
    playing: 'bg-green-100 text-green-800',
    closed: 'bg-gray-100 text-gray-800',
    cancelled: 'bg-red-100 text-red-800'
  }
  return colors[status] || 'bg-gray-100 text-gray-800'
}

// Confirmar cerrar sala
const confirmClose = () => {
  if (confirm('¿Estás seguro de cerrar esta sala? Los jugadores serán desconectados.')) {
    router.delete(getRoute('roomsDestroy', { id: props.room.id }))
  }
}

// Formatear tiempo
const formatTime = (timestamp: number | null) => {
  if (!timestamp) return '-'
  return new Date(timestamp * 1000).toLocaleTimeString('es-ES')
}
</script>

<template>
  <Head :title="`Sala ${room.code} - Trivia`" />

  <div class="py-6">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
      <Breadcrumb class="mb-2" :items="crumbs('Trivia', { label: 'Salas', route: getRoute('roomsIndex') }, `Sala ${room.code}`)" />
      <!-- Header -->
      <div class="flex items-start justify-between mb-6">
        <div>
          <div class="flex items-center gap-3 mt-2">
            <h1 class="text-2xl font-bold rs-text">
              {{ room.title }}
            </h1>
            <code class="rs-code px-2 py-1 rounded text-sm font-mono">
              {{ room.code }}
            </code>
            <span :class="['px-2 py-1 rounded-full text-xs font-medium', getStatusColor(room.status)]">
              {{ room.status }}
            </span>
          </div>
          <p class="text-sm rs-text-muted mt-1">
            {{ room.description || 'Sin descripción' }}
          </p>
        </div>

        <div class="flex gap-2">
          <button
            v-if="room.status === 'waiting'"
            :disabled="startingRoom"
            class="px-4 py-2 bg-emerald-600 text-white rounded-md text-sm font-medium hover:bg-emerald-700 disabled:opacity-50"
            @click="startRoom"
          >
            {{ startingRoom ? 'Iniciando…' : 'Iniciar partida' }}
          </button>
          <Link
            v-if="room.status === 'waiting'"
            :href="getRoute('roomsEdit', { id: room.id })"
            class="px-4 py-2 bg-yellow-600 text-white rounded-md text-sm font-medium hover:bg-yellow-700"
          >
            Editar
          </Link>
          <button
            v-if="room.status !== 'closed'"
            class="px-4 py-2 bg-red-600 text-white rounded-md text-sm font-medium hover:bg-red-700"
            @click="confirmClose"
          >
            Cerrar Sala
          </button>
        </div>
      </div>

      <RoomInvitePanel
        v-if="invite"
        class="mb-6"
        :room-id="String(room.id)"
        :room-title="room.title"
        :invite="invite"
        :can-regenerate="room.status === 'waiting'"
      />

      <!-- Stats Grid -->
      <div class="grid grid-cols-1 md:grid-cols-4 gap-4 mb-6">
        <div class="rs-card p-4 rounded-lg shadow-sm">
          <p class="text-sm rs-text-muted">
            Jugadores
          </p>
          <p class="text-2xl font-bold rs-text">
            {{ playerCount }} / {{ room.max_players }}
          </p>
        </div>
        <div class="rs-card p-4 rounded-lg shadow-sm">
          <p class="text-sm rs-text-muted">
            Preguntas
          </p>
          <p class="text-2xl font-bold rs-text">
            {{ room.question_count }}
          </p>
        </div>
        <div class="rs-card p-4 rounded-lg shadow-sm">
          <p class="text-sm rs-text-muted">
            Tiempo/Pregunta
          </p>
          <p class="text-2xl font-bold rs-text">
            {{ room.time_per_question }}s
          </p>
        </div>
        <div class="rs-card p-4 rounded-lg shadow-sm">
          <p class="text-sm rs-text-muted">
            Creada
          </p>
          <p class="text-lg font-bold rs-text">
            {{ new Date(room.created_at).toLocaleDateString() }}
          </p>
        </div>
      </div>

      <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <!-- Jugadores -->
        <div class="lg:col-span-2">
          <div class="rs-card shadow-sm rounded-lg overflow-hidden">
            <div class="rs-header-border px-6 py-4 border-b flex items-center justify-between">
              <h2 class="text-lg font-medium rs-text">
                👥 Jugadores Conectados ({{ playerCount }})
              </h2>
              <span class="text-xs rs-text-muted">Auto-refresh: 5s</span>
            </div>

            <div class="rs-divide max-h-96 overflow-y-auto">
              <div
                v-for="player in players"
                :key="player.player_id"
                class="rs-row-hover px-6 py-4 flex items-center justify-between"
              >
                <div class="flex items-center">
                  <div class="h-10 w-10 rounded-full bg-gradient-to-br from-blue-500 to-purple-500 flex items-center justify-center text-white font-bold">
                    {{ player.nickname?.charAt(0).toUpperCase() }}
                  </div>
                  <div class="ml-3">
                    <p class="text-sm font-medium rs-text">
                      {{ player.nickname }}
                    </p>
                    <p class="text-xs rs-text-muted">
                      ID: {{ player.player_id.substring(0, 8) }}...
                    </p>
                  </div>
                </div>
                <div class="text-right">
                  <span
                    :class="[
                      'px-2 py-1 rounded-full text-xs',
                      player.status === 'waiting'
                        ? 'bg-yellow-100 text-yellow-800'
                        : 'bg-green-100 text-green-800'
                    ]"
                  >
                    {{ player.status }}
                  </span>
                  <p class="text-xs rs-text-muted mt-1">
                    Unido: {{ formatTime(player.joined_at) }}
                  </p>
                </div>
              </div>

              <div v-if="players.length === 0" class="px-6 py-12 text-center rs-text-muted">
                <p class="text-4xl mb-2">
                  👻
                </p>
                <p>No hay jugadores conectados</p>
              </div>
            </div>
          </div>

          <!-- Ganadores / Premios -->
          <div v-if="winners.length > 0" class="rs-card shadow-sm rounded-lg overflow-hidden mt-6">
            <div class="rs-header-border px-6 py-4 border-b">
              <h2 class="text-lg font-medium rs-text">
                🏆 Ganadores y Premios
              </h2>
            </div>

            <div class="rs-divide">
              <div v-for="winner in winners" :key="winner.id" class="rs-row-hover px-6 py-4">
                <div class="flex items-center justify-between">
                  <div class="flex items-center gap-3">
                    <span class="text-lg font-bold rs-text">#{{ winner.finalRank }}</span>
                    <div>
                      <p class="text-sm font-medium rs-text">
                        {{ winner.name }}
                      </p>
                      <p class="text-xs rs-text-muted">
                        Premio: {{ winner.prizeWon.toFixed(2) }}
                      </p>
                    </div>
                  </div>
                  <div class="flex items-center gap-2">
                    <span :class="['px-2 py-1 rounded-full text-xs', prizeStatusColor[winner.prizeStatus] || 'bg-gray-100 text-gray-800']">
                      {{ prizeStatusLabel[winner.prizeStatus] || winner.prizeStatus }}
                    </span>
                    <button
                      v-if="winner.prizeStatus === 'claimed'"
                      class="px-3 py-1 bg-red-600 text-white rounded-md text-xs font-medium hover:bg-red-700"
                      @click="openDispute(winner.id)"
                    >
                      Disputar
                    </button>
                  </div>
                </div>

                <!-- Formulario de disputa (inline, solo para el ganador seleccionado) -->
                <div v-if="disputingWinnerId === winner.id" class="mt-3 p-3 rs-code rounded-md">
                  <label class="block text-xs font-medium rs-text-muted mb-1">
                    Tipo de motivo
                  </label>
                  <select v-model="disputeForm.reason_code" class="w-full text-sm rounded-md border-gray-300 mb-2">
                    <option v-for="r in TRIVIA_DISPUTE_REASONS" :key="r.code" :value="r.code">
                      {{ r.label }}
                    </option>
                  </select>
                  <label class="block text-xs font-medium rs-text-muted mb-1">
                    Motivo de la disputa (obligatorio, visible en el registro del movimiento)
                  </label>
                  <textarea
                    v-model="disputeForm.reason"
                    rows="2"
                    minlength="10"
                    maxlength="500"
                    class="w-full text-sm rounded-md border-gray-300"
                    placeholder="Ej: Anti-cheat detectó respuestas con tiempo imposible tras revisión manual del log de partida."
                  />
                  <p v-if="disputeForm.errors.reason" class="text-xs text-red-600 mt-1">
                    {{ disputeForm.errors.reason }}
                  </p>
                  <div class="flex justify-end gap-2 mt-2">
                    <button
                      class="px-3 py-1 text-xs font-medium rs-text-muted hover:opacity-75"
                      @click="disputingWinnerId = null"
                    >
                      Cancelar
                    </button>
                    <button
                      :disabled="disputeForm.processing || disputeForm.reason.length < 10"
                      class="px-3 py-1 bg-red-600 text-white rounded-md text-xs font-medium hover:bg-red-700 disabled:opacity-50"
                      @click="submitDispute(winner.id)"
                    >
                      Confirmar reversión del premio
                    </button>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>

        <!-- Info y Settings -->
        <div>
          <div class="rs-card shadow-sm rounded-lg p-6 mb-6">
            <h3 class="text-lg font-medium rs-text mb-4">
              ⚙️ Configuración
            </h3>
            <div class="space-y-3 text-sm">
              <div class="flex justify-between">
                <span class="rs-text-muted">Visibilidad:</span>
                <span class="font-medium">{{ room.visibility === 'private' ? '🔒 Privada' : 'Pública' }}</span>
              </div>
              <div class="flex justify-between">
                <span class="rs-text-muted">Permitir tarde:</span>
                <span class="font-medium">{{ room.settings?.allow_late_join ? 'Sí' : 'No' }}</span>
              </div>
              <div class="flex justify-between">
                <span class="rs-text-muted">Leaderboard:</span>
                <span class="font-medium">{{ room.settings?.show_leaderboard ? 'Sí' : 'No' }}</span>
              </div>
            </div>
          </div>

          <div class="rs-card shadow-sm rounded-lg p-6">
            <h3 class="text-lg font-medium rs-text mb-4">
              📝 Datos Técnicos
            </h3>
            <div class="space-y-2 text-xs rs-text-muted font-mono">
              <p>Room ID: {{ room.id }}</p>
              <p>Host ID: {{ room.host_id }}</p>
              <p>Status: {{ room.status }}</p>
              <p>Connection: pgsql_trivia</p>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.rs-text { color: var(--ds-text); }
.rs-text-muted { color: var(--ds-text-muted); }
.rs-card { background: var(--ds-surface); }
.rs-code { background: var(--ds-surface-2); }
.rs-header-border { border-color: var(--ds-border); }
.rs-divide > :not([hidden]) ~ :not([hidden]) { border-top: 1px solid var(--ds-border); }
.rs-row-hover:hover { background: var(--ds-surface-2); }
</style>
