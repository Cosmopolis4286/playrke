<script setup lang="ts">
import Breadcrumb from '@js/Components/Common/Breadcrumb/Breadcrumb.vue'
import { crumbs } from '@js/Components/Common/Breadcrumb/breadcrumbs'
import '@/css/games/bingo/bingo-game-rooms.css'

import { ref, computed } from 'vue'
import BingoGameRoomCard  from '@js/Components/games/bingo/Room/GameRooms/BingoGameRoomCard.vue'
import BingoPurchaseModalWrapper from '@js/Components/games/bingo/Card/PurchaseModal/BingoPurchaseModalWrapper.vue'
import BingoRoomInfoModal from '@js/Components/games/bingo/Room/GameRooms/BingoRoomInfoModal.vue'
import RoomTopBuyersModal from '@js/Components/games/bingo/Room/GameRooms/RoomTopBuyersModal.vue'
import BingoRulesModal    from '@js/Pages/Games/Bingo/Config/Rules/BingoRulesModal.vue'
import GameRoomsJoinByCodeModal from '@js/Components/games/bingo/Room/GameRooms/GameRoomsJoinByCodeModal.vue'
import GameRoomsKpiHeader from '@js/Components/games/bingo/Room/GameRooms/GameRoomsKpiHeader.vue'
import GameRoomsFilterBar from '@js/Components/games/bingo/Room/GameRooms/GameRoomsFilterBar.vue'

import { useGameRooms }             from '@js/composables/games/bingo/room/game-rooms/useGameRooms'
import { BINGO_ROOM_IMG } from '@js/modules/games/bingo/room/game-rooms/gameRoomUtils'

import type { BingoGameRoomsPageProps } from '@js/types/games/bingo/room/game-rooms/bingo-game-room'

const props = defineProps<BingoGameRoomsPageProps>()

const {
  filteredRooms,
  canBuy,
  getCountdown,
  showRulesModal,
  showRoomInfoModal,
  selectedRoomForInfo,
  openRoomInfo,
  closeRoomInfo,
  openPurchaseFromInfo,
  onPurchaseSuccess,
  modal,
  goToLobby,
  redirectingToLobby,
  joinByCode,
  filters,
  filtersLoading,
  filtersError,
  isFiltered,
  retryFilters,
  applyFilters,
  resetFilters,
  goToFilterPage,
  paginationState,
  nextRoomUnixDate,
  totalActiveRooms
} = useGameRooms(props)

// ── Modal "Ver Top de Compras" ──
const topBuyersRoomId = ref<string | null>(null)
const topBuyersRoomUuidCode = computed(() => {
  const room = filteredRooms.value.find((r) => r.id === topBuyersRoomId.value)
  return room?.uuid_code ?? null
})
function openTopBuyers(roomId: string) {
  topBuyersRoomId.value = roomId
}
function closeTopBuyers() {
  topBuyersRoomId.value = null
}
</script>

<template>
  <div class="game-rooms-page">
    <Breadcrumb class="mb-2" :items="crumbs('Bingo', 'Salas de juego')" />

    <!-- ── Botón flotante: reglamento del bingo ── -->
    <button
      type="button"
      class="grp-rules-fab"
      title="Ver reglamento del Bingo"
      aria-label="Ver reglamento del Bingo"
      @click="showRulesModal = true"
    >
      <i class="fas fa-book" />
    </button>

    <!-- ── Encabezado ── -->
    <div class="game-rooms-page__header">
      <div class="grp-header-glow" />
      <div class="grp-title-wrap">
        <span class="grp-dice grp-dice--1">&#9858;</span>
        <h1 class="game-rooms-page__title">
          {{ props.title ?? "SALAS DE JUEGO" }}
        </h1>
        <span class="grp-dice grp-dice--2">&#9858;</span>
      </div>
      <p class="game-rooms-page__subtitle">
        Selecciona una sala activa para comprar tus cartones
      </p>
      <div class="grp-header-line" />

      <div class="grp-toolbar">
        <div class="grp-toolbar__top">
          <GameRoomsKpiHeader
            :next-room-unix-date="nextRoomUnixDate"
            :total-active-rooms="totalActiveRooms"
            :loading="filtersLoading"
          />

          <button
            type="button"
            class="grp-join-code-btn"
            title="Unirse a una sala privada con código"
            @click="joinByCode.open()"
          >
            <i class="fas fa-key" />
          </button>
        </div>

        <GameRoomsFilterBar
          :filters="filters"
          :loading="filtersLoading"
          @apply="applyFilters"
          @reset="resetFilters"
        />
      </div>
    </div>

    <!-- ── Estado de consulta: carga, error o lista vacía ── -->
    <div
      v-if="filtersError"
      class="game-rooms-page__status game-rooms-page__status--error"
      role="alert"
      aria-live="assertive"
    >
      <i class="fas fa-triangle-exclamation grp-status-icon" aria-hidden="true" />
      <p class="grp-empty-title">
        {{ filtersError }}
      </p>
      <button
        type="button"
        class="grp-status-action"
        :disabled="filtersLoading"
        @click="retryFilters"
      >
        <i class="fas fa-rotate" :class="{ 'fa-spin': filtersLoading }" aria-hidden="true" />
        Reintentar
      </button>
    </div>

    <div
      v-else-if="filtersLoading && !filteredRooms.length"
      class="game-rooms-page__status"
      role="status"
      aria-live="polite"
    >
      <i class="fas fa-circle-notch fa-spin grp-status-icon" aria-hidden="true" />
      <p class="grp-empty-title">
        Cargando salas…
      </p>
    </div>

    <div v-else-if="!filteredRooms.length" class="game-rooms-page__empty">
      <i class="fas fa-door-closed grp-empty-icon" aria-hidden="true" />
      <p class="grp-empty-title">
        {{ isFiltered ? 'No hay salas que coincidan con estos filtros' : 'No hay salas disponibles' }}
      </p>
      <button
        v-if="isFiltered"
        type="button"
        class="grp-status-action"
        @click="resetFilters"
      >
        Limpiar filtros
      </button>
    </div>

    <div
      v-if="filtersLoading && filteredRooms.length"
      class="game-rooms-page__loading-note"
      role="status"
      aria-live="polite"
    >
      <i class="fas fa-circle-notch fa-spin" aria-hidden="true" />
      Actualizando salas…
    </div>

    <!-- ── Grid de tarjetas ──
         justify-content: center sobre el propio grid (no justify-items, que
         centra CADA item dentro de SU columna) centra el bloque de columnas
         completo dentro del contenedor cuando sobra espacio — con 1, 2, 3 o
         N cards el resultado es siempre el conjunto centrado, sin depender
         de un conteo condicional frágil. Columnas de ancho fijo (220px) +
         auto-fit: el navegador decide cuántas caben, sin breakpoints manuales. -->
    <div v-if="filteredRooms.length" class="game-rooms-page__grid-wrap mx-auto w-full max-w-[1180px] px-1" :aria-busy="filtersLoading">
      <div class="grp-cards-grid">
        <div
          v-for="(room, index) in filteredRooms"
          :key="room.id"
          class="flex"
        >
          <BingoGameRoomCard
            :room="room"
            :exchange-rate="props.exchangeRate ?? 1"
            :currency-sym="props.currencySym ?? ''"
            :countdown="getCountdown(room.id)"
            :index="index"
            @select="openRoomInfo"
            @show-top-buyers="openTopBuyers"
          />
        </div>
      </div>

      <!-- ── Paginación (solo cuando hay filtro activo con más de una página) ── -->
      <div
        v-if="isFiltered && paginationState && paginationState.last_page > 1"
        class="game-rooms-page__pagination"
      >
        <button
          type="button"
          class="grp-page-btn"
          :disabled="filtersLoading || paginationState.current_page <= 1"
          @click="goToFilterPage(paginationState.current_page - 1)"
        >
          <i class="fas fa-chevron-left" />
        </button>
        <span class="grp-page-info">
          Página {{ paginationState.current_page }} de {{ paginationState.last_page }}
        </span>
        <button
          type="button"
          class="grp-page-btn"
          :disabled="filtersLoading || paginationState.current_page >= paginationState.last_page"
          @click="goToFilterPage(paginationState.current_page + 1)"
        >
          <i class="fas fa-chevron-right" />
        </button>
      </div>
    </div>
  </div>

  <!-- ══ Modal de reglamento del bingo ══ -->
  <BingoRulesModal
    v-model="showRulesModal"
    :rules="props.bingoRules"
    :image="props.imageBingoRules"
  />

  <!-- ══ Modal de info de sala ══ -->
  <BingoRoomInfoModal
    v-if="showRoomInfoModal && selectedRoomForInfo"
    :room="selectedRoomForInfo"
    :countdown="getCountdown(selectedRoomForInfo.id)"
    :exchange-rate="props.exchangeRate ?? 1"
    :currency-sym="props.currencySym ?? 'USD'"
    :can-buy="canBuy"
    :bingo-room-img="BINGO_ROOM_IMG"
    :redirecting="redirectingToLobby"
    @close="closeRoomInfo"
    @go-lobby="goToLobby(selectedRoomForInfo.id)"
    @buy="openPurchaseFromInfo"
  />

  <!-- ══ Modal de compra ══ -->
  <BingoPurchaseModalWrapper
    :modal="modal"
    :exchange-rate="props.exchangeRate ?? 1"
    :guard="canBuy"
    @success="onPurchaseSuccess"
  />

  <!-- ══ Modal "Tengo un código" (unirse a sala privada) ══ -->
  <GameRoomsJoinByCodeModal
    :show="joinByCode.isOpen.value"
    :loading="joinByCode.loading.value"
    :error="joinByCode.error.value"
    :redirecting="joinByCode.redirecting.value"
    @submit="joinByCode.submit"
    @close="joinByCode.close"
  />

  <!-- ══ Modal "Ver Top de Compras" ══ -->
  <RoomTopBuyersModal
    :room-id="topBuyersRoomId"
    :room-uuid-code="topBuyersRoomUuidCode"
    @close="closeTopBuyers"
  />
</template>

<style>
/* .mt-2 y #app son ancestros fuera de este componente (vienen de
   auth-layout.blade.php), así que scoped no los alcanza. Son `display:
   block` con `height: auto`, por lo que no propagan la altura real de
   #content-scrollable (flex-grow-1) hacia .game-rooms-page — sin esto,
   `min-height: 100%` de abajo no tiene una base % válida y la página
   queda más corta que el espacio disponible (ver comentario en
   .game-rooms-page). Selector acotado con :has() para no afectar otras
   páginas que reusan el mismo layout. */
#app:has(> .game-rooms-page),
#slot-wrapper:has(> #app > .game-rooms-page) {
  flex: 1 1 0%;
  min-height: 0;
}
</style>

<style scoped>
.game-rooms-page,
.game-rooms-page *,
.game-rooms-page *::before,
.game-rooms-page *::after {
  box-sizing: border-box;
}

/* ═══════════════════════════════════════════════════════
   PÁGINA — fondo estelar directo (igual que Game/Index)
═══════════════════════════════════════════════════════ */
.game-rooms-page {
  flex: 1;
  /* El footer tiene altura variable en móvil (min-height: 0 !important en
     footer.blade.php bajo 576px, ver comentario ahí — el texto puede envolver
     en 2 líneas y superar los 44px "de referencia"). Calcular con
     calc(100vh - navbar - footer) asumía un footer fijo y se quedaba corto,
     generando ~9px de overflow-y en el contenedor scrollable padre.
     #content-scrollable ya es flex-grow-1 dentro de .wrapper (vh-100), así
     que mide el espacio real disponible: heredamos ese 100% en vez de
     recalcularlo con el viewport. */
  min-height: 100%;
  margin: -0.5rem -0.5rem 0;
  padding: 28px 12px 48px;
  position: relative;
  isolation: isolate;
  overflow-x: hidden;
  box-sizing: border-box;
  background: linear-gradient(160deg, #0a0f24 0%, #0c1230 45%, #060a18 100%);
}

@media (max-width: 380px) {
  .game-rooms-page { padding: 20px 8px 40px; }
}

/* ── Capa 1: estrellas finas — mayor densidad ── */
.game-rooms-page::before {
  content: "";
  position: absolute; inset: 0; z-index: -2; pointer-events: none;
  background-image:
    /* fila 1 */
    radial-gradient(1px 1px at  3%  4%, rgba(255,255,255,0.92) 0%, transparent 100%),
    radial-gradient(1px 1px at  9% 14%, rgba(255,255,255,0.60) 0%, transparent 100%),
    radial-gradient(1px 1px at 16%  2%, rgba(255,255,255,0.82) 0%, transparent 100%),
    radial-gradient(1px 1px at 22% 28%, rgba(255,255,255,0.48) 0%, transparent 100%),
    radial-gradient(1px 1px at 29%  9%, rgba(255,255,255,0.74) 0%, transparent 100%),
    radial-gradient(1px 1px at 36% 18%, rgba(255,255,255,0.55) 0%, transparent 100%),
    radial-gradient(1px 1px at 42%  5%, rgba(255,255,255,0.88) 0%, transparent 100%),
    radial-gradient(1px 1px at 50% 22%, rgba(255,255,255,0.66) 0%, transparent 100%),
    radial-gradient(1px 1px at 57%  8%, rgba(255,255,255,0.80) 0%, transparent 100%),
    radial-gradient(1px 1px at 63% 32%, rgba(255,255,255,0.52) 0%, transparent 100%),
    radial-gradient(1px 1px at 70%  3%, rgba(255,255,255,0.86) 0%, transparent 100%),
    radial-gradient(1px 1px at 77% 18%, rgba(255,255,255,0.68) 0%, transparent 100%),
    radial-gradient(1px 1px at 84%  7%, rgba(255,255,255,0.75) 0%, transparent 100%),
    radial-gradient(1px 1px at 91% 25%, rgba(255,255,255,0.58) 0%, transparent 100%),
    radial-gradient(1px 1px at 97% 12%, rgba(255,255,255,0.84) 0%, transparent 100%),
    /* fila 2 */
    radial-gradient(1px 1px at  5% 42%, rgba(255,255,255,0.62) 0%, transparent 100%),
    radial-gradient(1px 1px at 13% 55%, rgba(255,255,255,0.44) 0%, transparent 100%),
    radial-gradient(1px 1px at 21% 67%, rgba(255,255,255,0.78) 0%, transparent 100%),
    radial-gradient(1px 1px at 28% 48%, rgba(255,255,255,0.50) 0%, transparent 100%),
    radial-gradient(1px 1px at 35% 72%, rgba(255,255,255,0.70) 0%, transparent 100%),
    radial-gradient(1px 1px at 44% 58%, rgba(255,255,255,0.42) 0%, transparent 100%),
    radial-gradient(1px 1px at 51% 80%, rgba(255,255,255,0.82) 0%, transparent 100%),
    radial-gradient(1px 1px at 59% 45%, rgba(255,255,255,0.64) 0%, transparent 100%),
    radial-gradient(1px 1px at 67% 62%, rgba(255,255,255,0.56) 0%, transparent 100%),
    radial-gradient(1px 1px at 74% 78%, rgba(255,255,255,0.74) 0%, transparent 100%),
    radial-gradient(1px 1px at 81% 50%, rgba(255,255,255,0.48) 0%, transparent 100%),
    radial-gradient(1px 1px at 88% 68%, rgba(255,255,255,0.80) 0%, transparent 100%),
    radial-gradient(1px 1px at 94% 85%, rgba(255,255,255,0.52) 0%, transparent 100%),
    /* fila 3 */
    radial-gradient(1px 1px at  7% 88%, rgba(255,255,255,0.66) 0%, transparent 100%),
    radial-gradient(1px 1px at 18% 93%, rgba(255,255,255,0.44) 0%, transparent 100%),
    radial-gradient(1px 1px at 33% 87%, rgba(255,255,255,0.72) 0%, transparent 100%),
    radial-gradient(1px 1px at 48% 95%, rgba(255,255,255,0.58) 0%, transparent 100%),
    radial-gradient(1px 1px at 62% 90%, rgba(255,255,255,0.80) 0%, transparent 100%),
    radial-gradient(1px 1px at 78% 96%, rgba(255,255,255,0.46) 0%, transparent 100%),
    radial-gradient(1px 1px at 92% 89%, rgba(255,255,255,0.76) 0%, transparent 100%),
    /* estrellas coloreadas */
    radial-gradient(1.5px 1.5px at 11% 16%, rgba(190,210,255,0.95) 0%, transparent 100%),
    radial-gradient(1.5px 1.5px at 26%  6%, rgba(210,185,255,0.88) 0%, transparent 100%),
    radial-gradient(1.5px 1.5px at 46% 12%, rgba(180,225,255,0.90) 0%, transparent 100%),
    radial-gradient(1.5px 1.5px at 66% 19%, rgba(200,255,220,0.82) 0%, transparent 100%),
    radial-gradient(1.5px 1.5px at 85% 11%, rgba(255,240,180,0.85) 0%, transparent 100%),
    radial-gradient(1.5px 1.5px at 38% 60%, rgba(190,210,255,0.78) 0%, transparent 100%),
    radial-gradient(1.5px 1.5px at 72% 52%, rgba(255,200,200,0.72) 0%, transparent 100%),
    radial-gradient(1.5px 1.5px at 55% 76%, rgba(200,225,255,0.86) 0%, transparent 100%);
  animation: twinkle-a 7s ease-in-out infinite alternate;
}

/* ── Capa 2: estrellas grandes con halo ── */
.game-rooms-page::after {
  content: "";
  position: absolute; inset: 0; z-index: -1; pointer-events: none;
  background-image:
    radial-gradient(2px 2px at  8% 12%, rgba(255,255,255,0.96) 0%, transparent 100%),
    radial-gradient(2px 2px at 24% 35%, rgba(200,215,255,0.88) 0%, transparent 100%),
    radial-gradient(2px 2px at 40%  6%, rgba(255,255,255,0.84) 0%, transparent 100%),
    radial-gradient(2px 2px at 58% 22%, rgba(255,240,180,0.92) 0%, transparent 100%),
    radial-gradient(2px 2px at 74% 15%, rgba(180,200,255,0.86) 0%, transparent 100%),
    radial-gradient(2px 2px at 90% 38%, rgba(255,255,255,0.78) 0%, transparent 100%),
    radial-gradient(2px 2px at 15% 65%, rgba(200,255,240,0.82) 0%, transparent 100%),
    radial-gradient(2px 2px at 50% 55%, rgba(220,200,255,0.88) 0%, transparent 100%),
    radial-gradient(2px 2px at 80% 72%, rgba(255,255,255,0.90) 0%, transparent 100%),
    radial-gradient(2px 2px at 35% 82%, rgba(200,220,255,0.80) 0%, transparent 100%),
    radial-gradient(2px 2px at 68% 88%, rgba(255,250,200,0.84) 0%, transparent 100%),
    /* grandes con halo */
    radial-gradient(3px 3px at 19% 20%, rgba(255,255,255,1.00) 0%, rgba(210,230,255,0.20) 55%, transparent 100%),
    radial-gradient(3px 3px at 44% 14%, rgba(220,200,255,0.96) 0%, rgba(185,165,255,0.18) 55%, transparent 100%),
    radial-gradient(3px 3px at 69% 42%, rgba(255,255,255,0.94) 0%, rgba(225,245,255,0.15) 55%, transparent 100%),
    radial-gradient(3px 3px at 88% 60%, rgba(200,240,255,0.98) 0%, rgba(160,220,255,0.15) 55%, transparent 100%),
    radial-gradient(3px 3px at 30% 78%, rgba(255,240,160,0.90) 0%, rgba(255,220,100,0.12) 55%, transparent 100%),
    /* especiales con halo amplio */
    radial-gradient(4px 4px at 55% 30%, rgba(255,255,255,1.00) 0%, rgba(205,225,255,0.28) 50%, transparent 100%),
    radial-gradient(4px 4px at 12% 45%, rgba(255,248,200,0.95) 0%, rgba(255,240,160,0.18) 50%, transparent 100%);
  animation: twinkle-b 9s ease-in-out infinite alternate-reverse;
}

@keyframes twinkle-a {
  0%   { opacity: 0.55; } 40%  { opacity: 0.95; }
  70%  { opacity: 0.70; } 100% { opacity: 0.85; }
}
@keyframes twinkle-b {
  0%   { opacity: 0.70; } 35%  { opacity: 0.50; }
  65%  { opacity: 1.00; } 100% { opacity: 0.65; }
}

/* ── Botón flotante: reglamento del bingo ──
   position: absolute (no fixed) anclado a .game-rooms-page: el área de
   contenido tiene su propio scroll (#content-scrollable), independiente
   del viewport. Con fixed, el botón quedaba posicionado respecto a la
   ventana y terminaba solapado con el footer en vez de flotar dentro
   del contenido de la página. */
.grp-rules-fab {
  position: absolute;
  right: 16px;
  bottom: 18px;
  z-index: 50;
  width: 38px;
  height: 38px;
  border-radius: 50%;
  border: 1px solid rgba(123,79,255,0.35);
  background: linear-gradient(135deg, #2a1f5e 0%, #1a2a52 100%);
  color: #cdd8ff;
  font-size: 14px;
  display: flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  box-shadow: 0 4px 18px rgba(0,0,0,0.45), 0 0 0 0 rgba(123,79,255,0.5);
  transition: transform .2s ease, box-shadow .2s ease, color .2s ease, border-color .2s ease;
  animation: rulesFabPulse 3s ease-in-out infinite;
}

.grp-rules-fab:hover {
  transform: translateY(-2px) scale(1.06);
  color: #fff;
  border-color: rgba(42,245,152,0.6);
  box-shadow: 0 6px 22px rgba(0,0,0,0.5), 0 0 18px rgba(42,245,152,0.35);
}

.grp-rules-fab:active {
  transform: translateY(0) scale(0.97);
}

@keyframes rulesFabPulse {
  0%, 100% { box-shadow: 0 4px 18px rgba(0,0,0,0.45), 0 0 0 0 rgba(123,79,255,0.45); }
  50%      { box-shadow: 0 4px 18px rgba(0,0,0,0.45), 0 0 0 8px rgba(123,79,255,0); }
}

@media (max-width: 576px) {
  .grp-rules-fab {
    right: 12px;
    bottom: 14px;
    width: 34px;
    height: 34px;
    font-size: 12px;
  }
}

/* ═══════════════════════════════
   HEADER
═══════════════════════════════ */
.game-rooms-page__header {
  text-align: center;
  margin-bottom: 20px;
  position: relative;
  /* La animación (opacity+transform) crea su propio stacking context, así
     que el z-index del popover de fecha (dentro de .grp-toolbar, hijo de
     este header) solo compite DENTRO de este contexto — nunca contra
     .game-rooms-page__grid-wrap, que es HERMANO del header, no descendiente.
     Sin z-index aquí, el popover quedaba atrapado detrás de las cards pese
     a tener z-index alto en sí mismo. */
  z-index: 5;
  animation: fadeSlideDown 0.7s ease both;
}

@media (max-width: 380px) {
  .game-rooms-page__header { margin-bottom: 14px; }
}

@keyframes fadeSlideDown {
  from { opacity: 0; transform: translateY(-20px); }
  to   { opacity: 1; transform: translateY(0); }
}

.grp-header-glow {
  position: absolute;
  top: -60px; left: 50%; transform: translateX(-50%);
  width: 500px; height: 200px;
  background: radial-gradient(ellipse, rgba(123,79,255,0.25) 0%, transparent 70%);
  pointer-events: none;
}

.grp-title-wrap {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 10px;
  margin-bottom: 4px;
}

.grp-dice {
  font-size: 18px;
  filter: drop-shadow(0 0 8px rgba(42,245,152,0.6));
  animation: spinDice 8s linear infinite;
  color: #2af598;
  flex-shrink: 0;
}
.grp-dice--2 { animation-direction: reverse; animation-duration: 10s; color: #009efd; }

@media (max-width: 380px) {
  .grp-title-wrap { gap: 8px; }
  .grp-dice { font-size: 14px; }
}

@keyframes spinDice {
  0%   { transform: rotate(0deg);   }
  100% { transform: rotate(360deg); }
}

/* Fuente más "gaming/display" que Anton para el título — Orbitron ya se usa
   en los valores de KPI/timers de esta misma página (ver GameRoomsKpiHeader,
   RoomCardThumbnail), así que reutilizarla aquí da coherencia tipográfica
   en vez de mezclar una tercera fuente. */
.game-rooms-page__title {
  font-family: "Orbitron", "Anton", sans-serif;
  font-size: clamp(18px, 5vw, 28px);
  font-weight: 800;
  letter-spacing: 2px;
  color: #e0eaff;
  margin: 0;
  text-shadow:
    0 0 30px rgba(42,245,152,0.22),
    0 0 60px rgba(123,79,255,0.12),
    0 2px 4px rgba(0,0,0,0.5);
  background: linear-gradient(135deg, #e0eaff 0%, #a8c4ff 50%, #7b4fff 100%);
  -webkit-background-clip: text;
  -webkit-text-fill-color: transparent;
  background-clip: text;
}

.game-rooms-page__subtitle {
  font-size: 11px;
  color: #7a96c8;
  letter-spacing: 0.4px;
  margin: 0 0 10px;
  padding: 0 12px;
}

@media (max-width: 380px) {
  .game-rooms-page__title { letter-spacing: 1px; }
  .game-rooms-page__subtitle { font-size: 10px; }
}

.grp-header-line {
  width: 60px;
  height: 2px;
  margin: 0 auto;
  background: linear-gradient(90deg, transparent, #2af598, #009efd, transparent);
  border-radius: 2px;
  position: relative;
}
.grp-header-line::after {
  content: '';
  position: absolute;
  top: -1px; left: 50%; transform: translateX(-50%);
  width: 6px; height: 4px;
  background: #2af598;
  border-radius: 50%;
  box-shadow: 0 0 8px #2af598;
}

.grp-toolbar {
  display: flex; flex-direction: column; align-items: center;
  gap: 8px;
  margin: 10px auto 0; max-width: 620px; padding: 0 12px;
  /* Contexto de apilamiento propio, por encima del grid de cards: las cards
     tienen `animation` (crea stacking context) y su :key.hover sube z-index
     implícitamente, así que sin esto el popover de fecha (z-index:20, pero
     relativo a un ancestro con z-index menor) terminaba renderizando DEBAJO
     de las cards pese a estar antes en el DOM. */
  position: relative;
  z-index: 30;
}

.grp-toolbar__top {
  display: flex; align-items: center; justify-content: center; gap: 8px;
}

/* Botón "Código" — ícono circular compacto, separado de la fila de filtros
   para no competir visualmente con los pills de variante. */
.grp-join-code-btn {
  display: inline-flex; align-items: center; justify-content: center;
  flex-shrink: 0; width: 30px; height: 30px; border-radius: 50%;
  background: rgba(255,194,0,.08); border: 1px solid rgba(255,194,0,.28);
  color: #ffc200; font-size: 12px;
  cursor: pointer; transition: background .2s, transform .2s;
}
.grp-join-code-btn:hover {
  background: rgba(255,194,0,.18);
  transform: translateY(-1px) scale(1.05);
}

@media (max-width: 380px) {
  .grp-toolbar { gap: 6px; margin-top: 8px; }
  .grp-join-code-btn { width: 26px; height: 26px; font-size: 11px; }
}

.game-rooms-page__pagination {
  display: flex; align-items: center; justify-content: center; gap: 14px;
  margin: 28px auto 0;
}
.grp-page-btn {
  width: 32px; height: 32px; border-radius: 50%;
  background: rgba(255,255,255,.05); border: 1px solid rgba(255,255,255,.1);
  color: #c8d8f0; font-size: 12px; cursor: pointer;
  display: flex; align-items: center; justify-content: center;
  transition: background .15s;
}
.grp-page-btn:hover:not(:disabled) { background: rgba(255,255,255,.1); }
.grp-page-btn:disabled { opacity: .35; cursor: not-allowed; }
.grp-page-info { font-size: 11px; color: #7a96c8; font-weight: 600; }

/* ═══════════════════════════════
   EMPTY STATE — compacto y minimalista
═══════════════════════════════ */
.game-rooms-page__empty {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 12px;
  max-width: 320px;
  margin: 40px auto;
  padding: 28px 20px;
  border-radius: 20px;
  text-align: center;
  background: rgba(255,255,255,0.03);
  border: 1px solid rgba(255,255,255,0.08);
  animation: fadeSlideDown 0.5s ease both;
}

.grp-empty-icon {
  font-size: 26px;
  color: #4a6698;
  flex-shrink: 0;
}

.grp-empty-title {
  font-size: 13.5px;
  font-weight: 600;
  letter-spacing: 0.2px;
  color: #9fb3da;
  margin: 0;
}

/* ═══════════════════════════════
   GRID — auto-fit + justify-content:center centra el BLOQUE de columnas
   completo (a diferencia de justify-items, que centra cada card dentro de
   su propia columna y deja el conjunto pegado a la izquierda cuando el
   número de items no llena la última fila). Funciona igual con 1 o con 20
   cards, sin conteos condicionales.
═══════════════════════════════ */
.grp-cards-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(200px, 220px));
  justify-content: center;
  gap: 14px;
}

@media (min-width: 640px) {
  .grp-cards-grid { gap: 18px; }
}

@media (max-width: 380px) {
  .game-rooms-page__grid-wrap { padding: 0; }
  .grp-cards-grid { grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 10px; }
}

/* estilos del modal de info movidos a BingoRoomInfoModal.vue */
</style>
