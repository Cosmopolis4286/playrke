<script setup lang="ts">
import PageHeader from '@js/Components/Common/PageHeader/PageHeader.vue'
import { crumbs } from '@js/Components/Common/Breadcrumb/breadcrumbs'
/**
 * Juego responsable (jugador): límites de gasto diario/semanal/mensual en USD y
 * autoexclusión temporal. Bajar un límite rige ya; subirlo o quitarlo espera 24 h.
 */
import { onMounted, reactive } from 'vue'
import { useResponsibleGaming } from '@js/composables/games/bingo/player/useResponsibleGaming'
import { fmt } from '@js/composables/games/bingo/room/useBingoRoomFormatters'
import { RG_PERIOD_LABELS } from '@js/types/games/bingo/report/player-metrics'

const props = defineProps<{ title?: string; basePath?: string }>()

const { state, loading, saving, error, message, load, setLimit, selfExclude } = useResponsibleGaming(props.basePath)
const periods = ['daily', 'weekly', 'monthly'] as const
const draft = reactive<Record<'daily' | 'weekly' | 'monthly', string>>({ daily: '', weekly: '', monthly: '' })

onMounted(async () => {
  await load()
  for (const p of periods) draft[p] = state.value?.limits[p]?.toString() ?? ''
})

async function save(p: (typeof periods)[number]): Promise<void> {
  const raw = draft[p].trim()
  await setLimit(p, raw === '' ? null : Number(raw))
  draft[p] = state.value?.limits[p]?.toString() ?? draft[p]
}

function day(value: string | null): string {
  return value ? value.slice(0, 10) : '—'
}
</script>

<template>
  <div class="container-fluid">
    <PageHeader
      icon="fa-hand-holding-heart"
      title="Juego responsable"
      :breadcrumb-items="crumbs('Juego responsable')"
    />
    <p class="text-muted">
      Pon un tope a lo que gastas comprando cartones de Bingo y entrando a salas de pago de Trivia (el tope es uno solo para ambos juegos). Bajar un límite se aplica de inmediato; subirlo o quitarlo se aplica a las 24 h.
    </p>

    <div v-if="loading" class="text-muted">
      Cargando…
    </div>
    <template v-else-if="state">
      <div v-if="state.self_excluded_until" class="alert alert-warning">
        Estás autoexcluido: no puedes comprar cartones ni entrar a salas de pago de Trivia hasta el {{ day(state.self_excluded_until) }}.
      </div>
      <div v-if="message" class="alert alert-success py-2">
        {{ message }}
      </div>
      <div v-if="error" class="alert alert-danger py-2">
        {{ error }}
      </div>

      <div class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            Límites de gasto (USD)
          </h5>
        </div>
        <div class="card-body">
          <div v-for="p in periods" :key="p" class="row align-items-center mb-3">
            <div class="col-12 col-md-3">
              <strong>{{ RG_PERIOD_LABELS[p] }}</strong>
              <div class="small text-muted">
                Llevas {{ fmt.currency(state.spent[p]) }}
              </div>
              <div v-if="state.spent_by_game?.[p]" class="small text-muted">
                Bingo {{ fmt.currency(state.spent_by_game[p].bingo) }} · Trivia {{ fmt.currency(state.spent_by_game[p].trivia) }}
              </div>
            </div>
            <div class="col-8 col-md-5">
              <input
                v-model="draft[p]"
                type="number"
                min="1"
                step="1"
                class="form-control"
                placeholder="Sin límite"
              >
              <div v-if="state.pending && p in state.pending" class="small text-warning">
                Cambio pendiente a {{ state.pending[p] === null ? 'sin límite' : fmt.currency(state.pending[p] as number) }}
                (rige el {{ day(state.pending_effective_at) }}).
              </div>
            </div>
            <div class="col-4 col-md-2">
              <button
                type="button"
                class="btn btn-primary w-100"
                :disabled="saving"
                @click="save(p)"
              >
                Guardar
              </button>
            </div>
          </div>
        </div>
      </div>

      <div class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            Autoexclusión
          </h5>
        </div>
        <div class="card-body">
          <p class="text-muted">
            Bloquea tus compras de cartones y tus inscripciones a salas de pago de Trivia durante un tiempo. No se puede acortar una vez activada.
          </p>
          <button
            v-for="d in state.exclusion_days"
            :key="d"
            type="button"
            class="btn btn-outline-danger me-2 mb-2"
            :disabled="saving"
            @click="selfExclude(d)"
          >
            {{ d === 1 ? '1 día' : `${d} días` }}
          </button>
        </div>
      </div>
    </template>
    <div v-else-if="error" class="alert alert-danger">
      {{ error }}
    </div>
  </div>
</template>
