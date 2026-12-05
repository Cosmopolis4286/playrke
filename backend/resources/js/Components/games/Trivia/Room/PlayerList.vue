<script setup lang="ts">
import { ref, onMounted, onUnmounted, computed } from 'vue'
import type { Player, Team } from '@js/types/trivia'

interface Props {
  players:         Player[]
  hostId:          string
  currentPlayerId?: string
  teams?:          Team[]
  maxPlayers?:     number
}

const props = defineProps<Props>()

// ── Tiempo relativo ───────────────────────────────────────────────────────────
const now = ref(Date.now())
let timer: ReturnType<typeof setInterval> | null = null

onMounted(() => { timer = setInterval(() => { now.value = Date.now() }, 15_000) })
onUnmounted(() => { if (timer) clearInterval(timer) })

function timeAgo(iso: string | null | undefined): string {
  if (!iso) return ''
  // Normaliza "2026-04-29 10:30:00" → "2026-04-29T10:30:00Z" para parse seguro
  const normalized = iso.includes('T') ? iso : `${iso.replace(' ', 'T')}Z`
  const diff = Math.floor((now.value - new Date(normalized).getTime()) / 1000)
  if (diff < 5)           return 'ahora mismo'
  if (diff < 60)          return `hace ${diff}s`
  const m = Math.floor(diff / 60)
  if (m < 60)             return `hace ${m} min`
  const h = Math.floor(m / 60)
  if (h < 24)             return `hace ${h}h`
  const d = Math.floor(h / 24)
  return `hace ${d}d`
}

// ── Helpers visuales ──────────────────────────────────────────────────────────
const AVATAR_COLORS = [
  'from-violet-500 to-purple-600',
  'from-blue-500 to-indigo-600',
  'from-emerald-500 to-teal-600',
  'from-pink-500 to-rose-600',
  'from-amber-500 to-orange-600',
  'from-cyan-500 to-sky-600',
  'from-fuchsia-500 to-pink-600',
  'from-lime-500 to-green-600'
]

function avatarGradient(index: number): string {
  return AVATAR_COLORS[index % AVATAR_COLORS.length]
}

function isHost(id: string): boolean { return id === props.hostId }
function isMe(id: string): boolean   { return id === props.currentPlayerId }

function teamFor(player: Player): Team | undefined {
  if (!player.teamId || !props.teams) return undefined
  return props.teams.find(t => t.id === player.teamId)
}

// Cupos disponibles
const spotsLeft = computed(() => {
  if (!props.maxPlayers) return null
  return props.maxPlayers - props.players.length
})

// % ocupación para la barra de progreso
const occupancyPercent = computed(() => {
  if (!props.maxPlayers || props.maxPlayers === 0) return 0
  return Math.min(100, Math.round((props.players.length / props.maxPlayers) * 100))
})

const occupancyColor = computed(() => {
  if (occupancyPercent.value >= 90) return 'bg-red-400'
  if (occupancyPercent.value >= 70) return 'bg-amber-400'
  return 'bg-emerald-400'
})
</script>

<template>
  <div class="pl-panel rounded-2xl shadow-sm border-[1px] overflow-hidden">
    <!-- ── Header ─────────────────────────────────────────────────────────────── -->
    <div class="px-5 py-4 pl-border-b">
      <div class="flex items-center justify-between">
        <div class="flex items-center gap-2.5">
          <div class="w-8 h-8 rounded-[0.5rem] bg-indigo-900/30 flex items-center justify-center">
            <svg
              class="w-4 h-4 text-indigo-400"
              fill="none"
              stroke="currentColor"
              viewBox="0 0 24 24"
            >
              <path
                stroke-linecap="round"
                stroke-linejoin="round"
                stroke-width="2"
                d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z"
              />
            </svg>
          </div>
          <div>
            <h2 class="font-semibold pl-text text-sm leading-tight">
              Jugadores
            </h2>
            <p v-if="maxPlayers" class="text-[11px] pl-text-muted leading-tight">
              {{ players.length }} / {{ maxPlayers }}
              <span v-if="spotsLeft !== null && spotsLeft > 0" class="text-emerald-500"> · {{ spotsLeft }} cupos libres</span>
              <span v-else-if="spotsLeft === 0" class="text-red-500"> · Sala llena</span>
            </p>
          </div>
        </div>

        <!-- Badge contador -->
        <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-bold bg-indigo-900/40 text-indigo-300 tabular-nums">
          {{ players.length }}
        </span>
      </div>

      <!-- Barra de ocupación -->
      <div v-if="maxPlayers && players.length > 0" class="mt-3">
        <div class="h-1.5 w-full rounded-full pl-track overflow-hidden">
          <div
            class="h-full rounded-full transition-all duration-500"
            :class="occupancyColor"
            :style="{ width: occupancyPercent + '%' }"
          />
        </div>
      </div>
    </div>

    <!-- ── Empty state ─────────────────────────────────────────────────────────── -->
    <div v-if="players.length === 0" class="py-14 px-6 text-center">
      <div class="w-16 h-16 mx-auto mb-4 rounded-2xl pl-surface-2 flex items-center justify-center">
        <svg
          class="w-8 h-8 pl-text-muted"
          fill="none"
          stroke="currentColor"
          viewBox="0 0 24 24"
        >
          <path
            stroke-linecap="round"
            stroke-linejoin="round"
            stroke-width="1.5"
            d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z"
          />
        </svg>
      </div>
      <p class="font-medium pl-text-secondary text-sm">
        Aún no hay jugadores
      </p>
      <p class="text-xs pl-text-muted mt-1">
        ¡Sé el primero en unirte!
      </p>
    </div>

    <!-- ── Lista ───────────────────────────────────────────────────────────────── -->
    <ul v-else class="pl-divide">
      <li
        v-for="(player, index) in players"
        :key="player.id"
        :class="[
          'flex items-center gap-3 px-5 py-3.5 transition-colors',
          isMe(player.id)
            ? 'bg-indigo-900/10'
            : 'pl-row-hover',
        ]"
      >
        <!-- Avatar -->
        <div class="relative flex-shrink-0">
          <div
            :class="[
              'w-10 h-10 rounded-xl bg-gradient-to-br flex items-center justify-center text-white font-bold text-base shadow-sm select-none',
              avatarGradient(index),
              isMe(player.id) ? 'ring-2 ring-indigo-400 ring-offset-1 ring-offset-gray-800' : '',
            ]"
          >
            {{ (player.name ?? '?').charAt(0).toUpperCase() }}
          </div>
          <!-- Host crown -->
          <span
            v-if="isHost(player.id)"
            class="absolute -top-1.5 -right-1.5 text-[13px] leading-none drop-shadow"
            title="Anfitrión"
          >👑</span>
        </div>

        <!-- Info principal -->
        <div class="flex-1 min-w-0">
          <!-- Nombre + badges -->
          <div class="flex items-center gap-1.5 flex-wrap">
            <span
              :class="[
                'text-sm font-semibold truncate',
                isMe(player.id) ? 'text-indigo-300' : 'pl-text',
              ]"
            >{{ player.name ?? 'Jugador' }}</span>

            <span
              v-if="isMe(player.id)"
              class="px-1.5 py-0.5 rounded text-[10px] font-bold bg-indigo-900/50 text-indigo-300 uppercase tracking-wide"
            >Tú</span>

            <span
              v-if="isHost(player.id)"
              class="px-1.5 py-0.5 rounded text-[10px] font-bold bg-amber-900/30 text-amber-400 uppercase tracking-wide"
            >Host</span>
          </div>

          <!-- Fila secundaria: tiempo + equipo -->
          <div class="flex items-center gap-2 mt-0.5 flex-wrap">
            <!-- Timestamp -->
            <span v-if="player.joinedAt" class="flex items-center gap-1 text-[11px] pl-text-muted">
              <svg
                class="w-3 h-3 flex-shrink-0"
                fill="none"
                stroke="currentColor"
                viewBox="0 0 24 24"
              >
                <path
                  stroke-linecap="round"
                  stroke-linejoin="round"
                  stroke-width="2"
                  d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"
                />
              </svg>
              Se unió {{ timeAgo(player.joinedAt) }}
            </span>

            <!-- Separador -->
            <span v-if="player.joinedAt && teamFor(player)" class="pl-text-faint text-[11px]">·</span>

            <!-- Equipo -->
            <span
              v-if="teamFor(player)"
              class="flex items-center gap-1 text-[11px] font-medium px-1.5 py-0.5 rounded-full"
              :style="teamFor(player)?.color
                ? { backgroundColor: teamFor(player)!.color + '22', color: teamFor(player)!.color }
                : {}"
              :class="!teamFor(player)?.color ? 'pl-surface-2 pl-text-secondary' : ''"
            >
              <span v-if="teamFor(player)?.icon" class="text-[12px]">{{ teamFor(player)!.icon }}</span>
              {{ teamFor(player)!.name }}
            </span>
          </div>
        </div>

        <!-- Número de posición -->
        <div class="flex-shrink-0 flex flex-col items-end gap-1">
          <span
            :class="[
              'text-xs font-bold tabular-nums',
              index === 0 ? 'text-amber-500' : index === 1 ? 'text-gray-400' : index === 2 ? 'text-amber-700' : 'pl-text-faint',
            ]"
          >#{{ index + 1 }}</span>
        </div>
      </li>
    </ul>

    <!-- ── Footer ─────────────────────────────────────────────────────────────── -->
    <div
      v-if="players.length > 0 && !currentPlayerId"
      class="px-5 py-3 bg-gradient-to-r from-indigo-900/20 to-purple-900/10 border-t border-indigo-900/20"
    >
      <p class="text-xs text-indigo-400 text-center font-medium">
        ¡Únete para jugar con {{ players.length }} jugador{{ players.length !== 1 ? 'es' : '' }}!
      </p>
    </div>
  </div>
</template>

<style scoped>
.pl-panel { background: var(--ds-surface); border-color: var(--ds-border); }
.pl-border-b { border-bottom: 1px solid var(--ds-border); }
.pl-track { background: var(--ds-surface-2); }
.pl-surface-2 { background: var(--ds-surface-2); }
.pl-divide > :not([hidden]) ~ :not([hidden]) { border-top: 1px solid var(--ds-border); }
.pl-text { color: var(--ds-text); }
.pl-text-secondary { color: var(--ds-text-2); }
.pl-text-muted { color: var(--ds-text-muted); }
.pl-text-faint { color: var(--ds-text-muted); }
.pl-row-hover:hover { background: var(--ds-surface-2); }
</style>
