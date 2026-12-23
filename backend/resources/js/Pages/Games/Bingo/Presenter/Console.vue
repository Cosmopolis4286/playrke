<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import backendClient from '@/js/plugins/axios'
import { getBingoVariantDef } from '@js/modules/games/bingo/utils/bingoVariants'

interface PresenterState {
  host_paced: boolean
  paused: boolean
  waiting: boolean
  drawn: number[]
  total: number
  last: number | null
  status: string | null
  stream_url?: string | null
}

const props = defineProps<{
  room: { id: string; name: string; variant: string; host_paced: boolean; stream_url?: string | null }
  state: PresenterState
}>()

const state = ref<PresenterState>(props.state)
const busy = ref(false)
const errorMessage = ref('')
const announcement = ref('')
const streamUrl = ref(props.room.stream_url ?? '')

const totalChips = computed(() => getBingoVariantDef(props.room.variant).totalChips)
const allNumbers = computed(() => Array.from({ length: totalChips.value }, (_, i) => i + 1))
const drawnSet = computed(() => new Set(state.value.drawn))
const finished = computed(() => !['ACTIVE', 'IN_PROGRESS'].includes(state.value.status ?? ''))
const remaining = computed(() => totalChips.value - state.value.total)

const base = computed(() => `/bingo-presenter/${props.room.id}`)

async function call(path: string, body: Record<string, unknown> = {}): Promise<void> {
  if (busy.value) return
  busy.value = true
  errorMessage.value = ''
  try {
    const { data } = await backendClient.post<{ state: PresenterState }>(`${base.value}/${path}`, body)
    state.value = data.state
  } catch (err: any) {
    errorMessage.value = err?.response?.data?.message ?? 'No se pudo completar la acción.'
  } finally {
    busy.value = false
  }
}

async function refresh(): Promise<void> {
  try {
    const { data } = await backendClient.get<{ state: PresenterState }>(`${base.value}/state`)
    state.value = data.state
  } catch {
    /* el siguiente ciclo reintenta */
  }
}

/** Bola marcada en el tablero, pendiente de confirmar (evita un clic accidental). */
const pendingChip = ref<number | null>(null)

function pick(n: number): void {
  if (busy.value || finished.value || state.value.paused || drawnSet.value.has(n)) return
  pendingChip.value = pendingChip.value === n ? null : n
}

async function confirmChip(): Promise<void> {
  const chip = pendingChip.value
  if (chip === null) return
  await call('next', { chip })
  if (!errorMessage.value) pendingChip.value = null
}

/** Deshace la última bola (el presentador se equivocó): se quita del tablero de todos. */
async function undoLast(): Promise<void> {
  const last = state.value.last
  if (last === null || busy.value || finished.value) return
  if (!window.confirm(`¿Deshacer la bola ${last}? Se quita del tablero de todos los jugadores.`)) return
  await call('undo')
}

/** Publica (o quita, si está vacío) la transmisión que ven los jugadores. */
async function saveStream(): Promise<void> {
  await call('stream', { url: streamUrl.value.trim() || null })
  if (!errorMessage.value) streamUrl.value = state.value.stream_url ?? ''
}

async function sendAnnouncement(): Promise<void> {
  const message = announcement.value.trim()
  if (!message) return
  await call('announce', { message })
  if (!errorMessage.value) announcement.value = ''
}

let timer: ReturnType<typeof setInterval> | null = null
onMounted(() => { timer = setInterval(refresh, 1500) })
onUnmounted(() => { if (timer) clearInterval(timer) })
</script>

<template>
  <div class="presenter p-3">
    <div class="d-flex align-items-center gap-2 mb-3">
      <a href="/bingo-rooms" class="btn btn-sm btn-outline-secondary">← Salas</a>
      <h4 class="mb-0">
        Consola del presentador
      </h4>
      <span class="badge bg-danger ms-2">EN VIVO</span>
    </div>

    <div v-if="!room.host_paced" class="alert alert-warning">
      Esta sala no es En Vivo: el sistema canta las bolas automáticamente.
    </div>

    <template v-else>
      <div v-if="errorMessage" class="alert alert-danger py-2">
        {{ errorMessage }}
      </div>
      <div v-if="finished" class="alert alert-secondary py-2">
        La sala ya no está abierta para cantar bolas ({{ state.status ?? '—' }}).
      </div>

      <div class="row g-3">
        <div class="col-12 col-lg-4">
          <div class="presenter__ball" :class="{ 'presenter__ball--empty': state.last === null }">
            {{ state.last ?? '—' }}
          </div>
          <p class="text-center text-muted mt-2 mb-3">
            {{ state.total }} cantadas · {{ remaining }} restantes
          </p>

          <div class="d-grid gap-2">
            <button
              class="btn btn-primary btn-lg"
              :disabled="busy || finished || state.paused || pendingChip === null"
              @click="confirmChip"
            >
              {{ pendingChip === null ? 'Toca en el tablero la bola que salió' : `Confirmar bola ${pendingChip}` }}
            </button>
            <button
              class="btn btn-outline-secondary btn-sm"
              :disabled="busy || finished || state.paused"
              @click="call('next')"
            >
              Sortear con el sistema (aleatoria)
            </button>
            <button
              v-if="!state.paused"
              class="btn btn-outline-warning"
              :disabled="busy || finished"
              @click="call('pause')"
            >
              Pausar
            </button>
            <button
              v-else
              class="btn btn-warning"
              :disabled="busy || finished"
              @click="call('resume')"
            >
              Reanudar
            </button>
          </div>
          <button
            class="btn btn-outline-danger btn-sm mt-3"
            :disabled="busy || finished || state.last === null"
            @click="undoLast"
          >
            Deshacer bola {{ state.last ?? '' }}
          </button>
          <p v-if="state.paused" class="text-warning small mt-2 mb-0">
            Sorteo en pausa: los jugadores ven el aviso.
          </p>

          <div class="input-group mt-4">
            <input
              v-model="streamUrl"
              class="form-control"
              maxlength="255"
              placeholder="Transmisión: enlace de YouTube, Twitch o Vimeo"
              @keyup.enter="saveStream"
            >
            <button class="btn btn-outline-secondary" :disabled="busy || finished" @click="saveStream">
              {{ streamUrl.trim() ? 'Publicar' : 'Quitar' }}
            </button>
          </div>

          <div class="input-group mt-2">
            <input
              v-model="announcement"
              class="form-control"
              maxlength="140"
              placeholder="Aviso a los jugadores (ej. ¡Va la línea!)"
              @keyup.enter="sendAnnouncement"
            >
            <button class="btn btn-outline-primary" :disabled="busy || finished || !announcement.trim()" @click="sendAnnouncement">
              Enviar
            </button>
          </div>
        </div>

        <div class="col-12 col-lg-8">
          <div class="presenter__board">
            <span
              v-for="n in allNumbers"
              :key="n"
              class="presenter__cell"
              :class="{ 'presenter__cell--drawn': drawnSet.has(n), 'presenter__cell--last': n === state.last, 'presenter__cell--pending': n === pendingChip }"
              role="button"
              @click="pick(n)"
            >{{ n }}</span>
          </div>
        </div>
      </div>
    </template>
  </div>
</template>

<style scoped>
.presenter__ball {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 12rem;
  height: 12rem;
  margin: 0 auto;
  border-radius: 50%;
  font-size: 5rem;
  font-weight: 700;
  color: #fff;
  background: #d6336c;
}
.presenter__ball--empty { background: #adb5bd; }
.presenter__board {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(2.6rem, 1fr));
  gap: 0.4rem;
}
.presenter__cell {
  display: flex;
  align-items: center;
  justify-content: center;
  height: 2.6rem;
  border-radius: 0.4rem;
  border: 1px solid rgba(128, 128, 128, 0.35);
  opacity: 0.55;
}
.presenter__cell--drawn { opacity: 1; background: #198754; color: #fff; border-color: #198754; }
.presenter__cell { cursor: pointer; }
.presenter__cell--drawn { cursor: default; }
.presenter__cell--pending { opacity: 1; outline: 3px solid #0d6efd; }
.presenter__cell--last { background: #d6336c; border-color: #d6336c; }
</style>
