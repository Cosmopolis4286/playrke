<script setup lang="ts">
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { Head, usePage } from '@inertiajs/vue3'
import TriviaArcadePage from '@js/Components/games/Trivia/Arcade/TriviaArcadePage.vue'
import RoomNotice from '@js/Components/games/Trivia/Room/RoomNotice.vue'
import RoomStartCountdown from '@js/Components/games/Trivia/Room/RoomStartCountdown.vue'
import RoomBusyOverlay from '@js/Components/games/Trivia/Room/RoomBusyOverlay.vue'
import RoomJoinProcessing from '@js/Components/games/Trivia/Room/RoomJoinProcessing.vue'
import RoomHeader from '@js/Components/games/Trivia/Room/RoomHeader.vue'
import PlayerList from '@js/Components/games/Trivia/Room/PlayerList.vue'
import TeamSelector from '@js/Components/games/Trivia/Room/TeamSelector.vue'
import JoinPanel from '@js/Components/games/Trivia/Room/JoinPanel.vue'
import JoinConfirmModal from '@js/Components/games/Trivia/Room/JoinConfirmModal.vue'
import JoinedStatus from '@js/Components/games/Trivia/Room/JoinedStatus.vue'
import RoomInfoBox from '@js/Components/games/Trivia/Room/RoomInfoBox.vue'
import ConnectionStatusPill from '@js/Components/games/Trivia/Room/ConnectionStatusPill.vue'
import { useTriviaRoomEcho } from '@js/composables/games/trivia/room/useTriviaRoomEcho'
import { useTriviaRoomJoin } from '@js/composables/games/trivia/room/useTriviaRoomJoin'
import { useTriviaRoomStatusPoll } from '@js/composables/games/trivia/room/useTriviaRoomStatusPoll'
import backendClient from '@js/plugins/axios'
import { useScheduledCountdown } from '@js/composables/games/trivia/room/useScheduledCountdown'
import type { Room, Player, Team } from '@js/types/trivia'

const page = usePage()

// La ruta siempre requiere auth — authName resuelve nombre del usuario autenticado.
const authName = computed<string>(() => {
  const auth = (page.props as any).auth?.user
  if (!auth) return 'Jugador'
  // Ante otros jugadores solo se muestra el nombre de usuario, nunca nombre y apellido.
  return auth.username || 'Jugador'
})

interface Props {
  room: Room
  teams?: Team[]
  gameMode?: 'free_for_all' | 'teams' | 'duel'
  initialPlayers: Player[]
  alreadyJoined: boolean
  currentUserId: string
  userWallet?: { balance: number; symbol: string; currencyId: string; found: boolean } | null
}

const props = defineProps<Props>()

const players        = ref<Player[]>(props.initialPlayers)
const selectedTeamId = ref<string | null>(null)

const requiresTeamSelection = computed(() =>
  props.gameMode === 'teams' || props.gameMode === 'duel'
)

const currentPlayer = ref<Player | null>(
  props.alreadyJoined
    ? (props.initialPlayers.find(p => p.id === props.currentUserId) ?? null)
    : null
)

const {
  hasJoined, isLoading, joinError, showConfirmModal,
  feeWithoutCurrency, hasInsufficientFunds, walletNotFound,
  openJoinModal, closeConfirmModal, confirmAndJoin
} = useTriviaRoomJoin({
  room: props.room,
  currentUserId: props.currentUserId,
  userWallet: props.userWallet,
  alreadyJoined: props.alreadyJoined,
  authName,
  requiresTeamSelection,
  selectedTeamId: computed(() => selectedTeamId.value),
  onJoined: (player) => {
    if (!players.value.find(p => p.id === player.id)) {
      players.value.push(player)
    }
    currentPlayer.value = player
    // El canal de la sala es privado: recién inscrito, ya puede recibir los eventos en vivo.
    subscribe()
  }
})

const { connectionStatus, subscribe, unsubscribe } = useTriviaRoomEcho({
  roomId: props.room.id,
  roomCode: props.room.code,
  onPlayerJoined: (player) => {
    if (!players.value.find(p => p.id === player.id)) {
      players.value.push(player)
    }
  },
  onPlayerLeft: (playerId) => {
    players.value = players.value.filter(p => p.id !== playerId)
  },
  // Una ráfaga grande de entradas no cabe en un aviso: se recarga la lista completa.
  onPlayersOverflow: () => { void reloadPlayers() },
  onGameStarted: (gameId) => {
    // Redirige a la página de juego usando el gameId recibido
    window.location.href = `/trivia/play/${gameId}`
  }
})

async function reloadPlayers(): Promise<void> {
  try {
    const { data } = await backendClient.get(`/trivia/room/${props.room.code}/state`, { params: { players: 1 } })
    if (Array.isArray(data.players)) players.value = data.players
  } catch { /* sin red: los próximos avisos la completan */ }
}

// ── Respaldo por polling (evento perdido o llegada tarde) ─────────────────────
const roomCancelled = ref(false)
const { scheduledAt: polledScheduledAt } = useTriviaRoomStatusPoll({
  roomCode: props.room.code,
  enabled: computed(() => hasJoined.value || props.alreadyJoined),
  connectionStatus,
  onPlaying: (gameId) => { window.location.href = `/trivia/play/${gameId}` },
  onCancelled: () => { roomCancelled.value = true }
})

// ── Hora de inicio + cuenta regresiva ─────────────────────────────────────────
const scheduledAt = computed(() => polledScheduledAt.value ?? props.room.scheduledAt ?? null)
const { startLabel, countdown } = useScheduledCountdown(scheduledAt)

// ── Lifecycle ─────────────────────────────────────────────────────────────────
onMounted(() => { if (props.alreadyJoined) subscribe() })
onUnmounted(unsubscribe)

// ── Computed helpers ──────────────────────────────────────────────────────────
const notJoined           = computed(() => !hasJoined.value && !props.alreadyJoined && !joinError.value)
const showAuthJoinButton  = computed(() => notJoined.value && !isLoading.value)
const showAuthJoinLoading = computed(() => notJoined.value && isLoading.value)
const statusDot = computed(() => ({
  connected: 'bg-emerald-400',
  reconnecting: 'bg-amber-400 animate-pulse',
  disconnected: 'bg-gray-400'
})[connectionStatus.value])
const statusLabel = computed(() => ({
  connected: 'En tiempo real',
  reconnecting: 'Reconectando...',
  disconnected: 'Sin conexión'
})[connectionStatus.value])
</script>

<template>
  <Head :title="`Sala ${room.code} · Trivia`" />

  <TriviaArcadePage width="medium">
    <ConnectionStatusPill :status-dot="statusDot" :status-label="statusLabel" />

    <Transition name="fade">
      <RoomBusyOverlay v-if="isLoading" message="Uniéndose a la sala..." />
    </Transition>

    <RoomHeader
      :room="room"
      :player-count="players.length"
      :max-players="room.maxPlayers"
    />

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
      <div class="lg:col-span-2">
        <PlayerList
          :players="players"
          :host-id="room.hostId"
          :current-player-id="currentPlayer?.id ?? (hasJoined ? currentUserId : undefined)"
          :teams="teams"
          :max-players="room.maxPlayers"
        />
      </div>

      <div class="space-y-4">
        <RoomNotice v-if="roomCancelled" title="La sala se canceló">
          Si pagaste la entrada, se reembolsa a tu billetera.
          <a href="/trivia/lobby" class="underline">Volver al lobby</a>
        </RoomNotice>

        <RoomNotice v-if="!roomCancelled && (room.minPlayers ?? 1) > 1" title="Mínimo de jugadores">
          Esta sala inicia con al menos {{ room.minPlayers }} jugadores
          ({{ players.length }} inscritos). Si no se completa, se cancela y se reembolsa la entrada.
        </RoomNotice>

        <RoomNotice v-if="!roomCancelled && (room.entryFee ?? 0) > 0" title="Juego responsable">
          Puedes ponerte un límite de gasto o autoexcluirte.
          <a href="/trivia/responsible-gaming" class="underline">Ir a Juego responsable</a>
        </RoomNotice>

        <RoomStartCountdown v-if="startLabel && !roomCancelled" :start-label="startLabel" :countdown="countdown" />

        <Transition name="slide-down">
          <RoomNotice v-if="joinError" title="Acceso denegado" tone="danger">
            {{ joinError }}
          </RoomNotice>
        </Transition>

        <Transition name="slide-down">
          <TeamSelector
            v-if="requiresTeamSelection && !hasJoined"
            :teams="teams"
            :game-mode="gameMode"
            :selected-team-id="selectedTeamId"
            @update:selected-team-id="selectedTeamId = $event"
          />
        </Transition>

        <Transition name="slide-down">
          <JoinPanel
            v-if="showAuthJoinButton"
            :room="room"
            :auth-name="authName"
            :user-wallet="userWallet"
            :fee-without-currency="feeWithoutCurrency"
            :has-insufficient-funds="hasInsufficientFunds"
            :wallet-not-found="walletNotFound"
            @join="openJoinModal"
          />
        </Transition>

        <Transition name="slide-down">
          <RoomJoinProcessing v-if="showAuthJoinLoading" title="Procesando entrada..." detail="Descontando de tu wallet" />
        </Transition>

        <Transition name="slide-down">
          <JoinedStatus
            v-if="hasJoined"
            :status-dot="statusDot"
            :status-label="statusLabel"
            :player-count="players.length"
          />
        </Transition>

        <RoomInfoBox :question-count="room.questionCount" :time-per-question="room.timePerQuestion" />
      </div>
    </div>
  </TriviaArcadePage>

  <JoinConfirmModal
    :show="showConfirmModal"
    :room="room"
    :user-wallet="userWallet"
    :has-insufficient-funds="hasInsufficientFunds"
    :is-loading="isLoading"
    @close="closeConfirmModal"
    @confirm="confirmAndJoin"
  />
</template>

<style scoped>
.fade-enter-active, .fade-leave-active { transition: opacity 0.2s; }
.fade-enter-from, .fade-leave-to { opacity: 0; }

.slide-down-enter-active { transition: all 0.25s ease-out; }
.slide-down-leave-active { transition: all 0.15s ease-in; }
.slide-down-enter-from   { opacity: 0; transform: translateY(-8px); }
.slide-down-leave-to     { opacity: 0; transform: translateY(-4px); }
</style>
