<script setup lang="ts">
import PageHeader from '@js/Components/Common/PageHeader/PageHeader.vue'
import { crumbs } from '@js/Components/Common/Breadcrumb/breadcrumbs'
/** Métricas de Trivia: banco de preguntas, embudo y abandono, economía por sala y disputas de premios. */
import { computed, onMounted, ref } from 'vue'
import AntiCheatBlock from '@js/Components/games/Trivia/Metrics/AntiCheatBlock.vue'
import DifficultyBlock from '@js/Components/games/Trivia/Metrics/DifficultyBlock.vue'
import LatencyBlock from '@js/Components/games/Trivia/Metrics/LatencyBlock.vue'
import PeakHoursBlock from '@js/Components/games/Trivia/Metrics/PeakHoursBlock.vue'
import PvpBlock from '@js/Components/games/Trivia/Metrics/PvpBlock.vue'
import ResponsibleGamingBlock from '@js/Components/games/Trivia/Metrics/ResponsibleGamingBlock.vue'
import PowerUpsBlock from '@js/Components/games/Trivia/Metrics/PowerUpsBlock.vue'
import RetentionBlock from '@js/Components/games/Trivia/Metrics/RetentionBlock.vue'
import { useTriviaMetrics } from '@js/composables/games/trivia/useTriviaMetrics'
import type { QuestionFlag } from '@js/types/games/trivia/metrics'

defineProps<{ title?: string }>()

const iso = (d: Date): string => d.toISOString().slice(0, 10)
const from = ref(iso(new Date(Date.now() - 29 * 86400000)))
const to = ref(iso(new Date()))
const invalidRange = computed(() => !!from.value && !!to.value && from.value > to.value)

const { questions, funnel, economy, disputes, powerups, retention, anticheat, difficulty, latency, peakHours, responsibleGaming, pvp, loading, errors, load } = useTriviaMetrics()
const reload = (): Promise<void> => (invalidRange.value ? Promise.resolve() : load(from.value, to.value))

const pct = (n: number | null | undefined): string => (n === null || n === undefined ? '—' : `${n}%`)
const usd = (n: number): string => `$${n.toFixed(2)}`
const optionLetter = (i: number | null): string => (i === null ? '—' : String.fromCharCode(65 + i))
const FLAG_LABEL: Record<QuestionFlag, string> = { too_easy: 'Muy fácil', too_hard: 'Muy difícil', suspect_key: 'Clave dudosa' }

onMounted(reload)
</script>

<template>
  <div class="container-fluid">
    <PageHeader
      icon="fa-chart-line"
      title="Métricas de Trivia"
      :breadcrumb-items="crumbs('Trivia', 'Métricas')"
    />

    <div class="row g-2 align-items-end mb-3">
      <div class="col-6 col-md-3">
        <label class="form-label small mb-0">Desde</label>
        <input v-model="from" type="date" class="form-control">
      </div>
      <div class="col-6 col-md-3">
        <label class="form-label small mb-0">Hasta</label>
        <input v-model="to" type="date" class="form-control">
      </div>
      <div class="col-12 col-md-2">
        <button
          type="button"
          class="btn btn-primary w-100"
          :disabled="loading || invalidRange"
          @click="reload"
        >
          Actualizar
        </button>
      </div>
    </div>

    <div v-if="loading" class="text-muted">
      Cargando…
    </div>
    <template v-else>
      <!-- Embudo y abandono -->
      <div class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            Embudo de salas
          </h5>
        </div>
        <div class="card-body">
          <div v-if="errors.funnel" class="alert alert-warning mb-0">
            {{ errors.funnel }}
          </div>
          <template v-else-if="funnel">
            <table class="table table-sm">
              <tbody>
                <tr v-for="s in funnel.funnel" :key="s.step">
                  <td>{{ s.label }}</td>
                  <td class="text-end">
                    {{ s.count }}
                  </td>
                  <td class="text-end text-muted">
                    {{ pct(s.pct) }}
                  </td>
                </tr>
              </tbody>
            </table>
            <p class="small mb-2">
              Salieron del lobby antes de empezar: <strong>{{ funnel.lobby_abandoned }}</strong> ({{ pct(funnel.lobby_abandoned_pct) }}).
              Salas:
              <span v-for="(n, k) in funnel.rooms" :key="k" class="badge bg-secondary ms-1">{{ k }}: {{ n }}</span>
            </p>
            <h6 class="mt-3">
              Respuestas por pregunta (curva de abandono)
            </h6>
            <p v-if="!funnel.curve.length" class="text-muted small mb-0">
              Aún no hay partidas con este registro. {{ funnel.curve_note }}
            </p>
            <table v-else class="table table-sm mb-0">
              <thead>
                <tr>
                  <th>Pregunta</th><th class="text-end">
                    Partidas
                  </th><th class="text-end">
                    Jugadores
                  </th><th class="text-end">
                    Respondieron
                  </th><th class="text-end">
                    %
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="c in funnel.curve" :key="c.question">
                  <td>#{{ c.question }}</td>
                  <td class="text-end">
                    {{ c.games }}
                  </td>
                  <td class="text-end">
                    {{ c.players }}
                  </td>
                  <td class="text-end">
                    {{ c.answered }}
                  </td>
                  <td class="text-end" :class="(c.answered_pct ?? 100) < 70 ? 'text-danger' : ''">
                    {{ pct(c.answered_pct) }}
                  </td>
                </tr>
              </tbody>
            </table>
          </template>
        </div>
      </div>

      <!-- Economía -->
      <div class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            Economía por sala
          </h5>
        </div>
        <div class="card-body">
          <div v-if="errors.economy" class="alert alert-warning mb-0">
            {{ errors.economy }}
          </div>
          <template v-else-if="economy">
            <div class="row text-center mb-3">
              <div class="col-6 col-md-3">
                <h4>{{ usd(economy.totals.entries_usd) }}</h4><p class="mb-0 small">
                  Entradas
                </p>
              </div>
              <div class="col-6 col-md-3">
                <h4>{{ usd(economy.totals.prizes_usd) }}</h4><p class="mb-0 small">
                  Premios pagados
                </p>
              </div>
              <div class="col-6 col-md-3">
                <h4 :class="economy.totals.margin_usd < 0 ? 'text-danger' : 'text-success'">
                  {{ usd(economy.totals.margin_usd) }}
                </h4><p class="mb-0 small">
                  Margen
                </p>
              </div>
              <div class="col-6 col-md-3">
                <h4>{{ pct(economy.avg_occupancy_pct) }}</h4><p class="mb-0 small">
                  Ocupación media ({{ economy.rooms_closed }} salas, {{ economy.rooms_cancelled }} canceladas)
                </p>
              </div>
            </div>
            <table class="table table-sm">
              <thead>
                <tr>
                  <th>Categoría</th><th class="text-end">
                    Salas
                  </th><th class="text-end">
                    Jugadores
                  </th><th class="text-end">
                    Entradas
                  </th><th class="text-end">
                    Margen
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="c in economy.by_category" :key="c.category">
                  <td>{{ c.category }}</td>
                  <td class="text-end">
                    {{ c.rooms }}
                  </td>
                  <td class="text-end">
                    {{ c.players }}
                  </td>
                  <td class="text-end">
                    {{ usd(c.entries_usd) }}
                  </td>
                  <td class="text-end">
                    {{ usd(c.margin_usd) }}
                  </td>
                </tr>
              </tbody>
            </table>
            <div class="table-responsive">
              <table class="table table-sm mb-1">
                <thead>
                  <tr>
                    <th>Sala</th><th class="text-end">
                      Jugadores
                    </th><th class="text-end">
                      Ocupación
                    </th><th class="text-end">
                      Entradas
                    </th><th class="text-end">
                      Premios
                    </th><th class="text-end">
                      Margen
                    </th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="r in economy.rooms" :key="r.code">
                    <td>{{ r.title }} <span class="text-muted small">{{ r.code }}</span></td>
                    <td class="text-end">
                      {{ r.players }}/{{ r.max_players }}
                    </td>
                    <td class="text-end">
                      {{ pct(r.occupancy_pct) }}
                    </td>
                    <td class="text-end">
                      {{ usd(r.entries_usd) }}
                    </td>
                    <td class="text-end">
                      {{ usd(r.prizes_usd) }}
                    </td>
                    <td class="text-end" :class="r.margin_usd < 0 ? 'text-danger' : ''">
                      {{ usd(r.margin_usd) }}
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
            <p class="text-muted small mb-0">
              {{ economy.note }}
            </p>
          </template>
        </div>
      </div>

      <!-- Preguntas -->
      <div class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            Calidad del banco de preguntas
          </h5>
        </div>
        <div class="card-body">
          <div v-if="errors.questions" class="alert alert-warning mb-0">
            {{ errors.questions }}
          </div>
          <template v-else-if="questions">
            <p class="small">
              {{ questions.questions_answered }} preguntas respondidas, <strong>{{ questions.flagged }}</strong> con alerta
              (mínimo {{ questions.min_sample }} respuestas para alertar) · {{ questions.active_without_answers }} activas sin uso en el rango.
            </p>
            <div class="row">
              <div class="col-md-6">
                <table class="table table-sm">
                  <thead>
                    <tr>
                      <th>Categoría</th><th class="text-end">
                        Respuestas
                      </th><th class="text-end">
                        Acierto
                      </th><th class="text-end">
                        ms
                      </th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="g in questions.by_category" :key="g.key">
                      <td>{{ g.key }}</td>
                      <td class="text-end">
                        {{ g.answers }}
                      </td>
                      <td class="text-end">
                        {{ pct(g.correct_pct) }}
                      </td>
                      <td class="text-end">
                        {{ g.avg_ms }}
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
              <div class="col-md-6">
                <table class="table table-sm">
                  <thead>
                    <tr>
                      <th>Dificultad</th><th class="text-end">
                        Respuestas
                      </th><th class="text-end">
                        Acierto
                      </th><th class="text-end">
                        ms
                      </th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="g in questions.by_difficulty" :key="g.key">
                      <td>{{ g.key }}</td>
                      <td class="text-end">
                        {{ g.answers }}
                      </td>
                      <td class="text-end">
                        {{ pct(g.correct_pct) }}
                      </td>
                      <td class="text-end">
                        {{ g.avg_ms }}
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>
            <div class="table-responsive">
              <table class="table table-sm mb-0">
                <thead>
                  <tr>
                    <th>Pregunta</th><th class="text-end">
                      Respuestas
                    </th><th class="text-end">
                      Acierto
                    </th><th class="text-end">
                      Más elegida
                    </th><th class="text-end">
                      Correcta
                    </th><th>Alerta</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="q in questions.questions" :key="q.question_id">
                    <td>{{ q.text }}</td>
                    <td class="text-end">
                      {{ q.answers }}
                    </td>
                    <td class="text-end">
                      {{ pct(q.correct_pct) }}
                    </td>
                    <td class="text-end">
                      {{ optionLetter(q.top_option) }} ({{ pct(q.top_option_pct) }})
                    </td>
                    <td class="text-end">
                      {{ optionLetter(q.correct_option) }}
                    </td>
                    <td>
                      <span v-for="f in q.flags" :key="f" class="badge bg-warning text-dark me-1">{{ FLAG_LABEL[f] }}</span>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </template>
        </div>
      </div>

      <!-- Disputas -->
      <div class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            Disputas de premios
          </h5>
        </div>
        <div class="card-body">
          <div v-if="errors.disputes" class="alert alert-warning mb-0">
            {{ errors.disputes }}
          </div>
          <template v-else-if="disputes">
            <p class="small">
              <strong>{{ disputes.total }}</strong> disputas ({{ pct(disputes.dispute_pct) }} de {{ disputes.winners_in_range }} premios del rango) ·
              tiempo medio desde el fin de la sala: {{ disputes.avg_hours_after_room_end ?? '—' }} h
            </p>
            <table class="table table-sm">
              <thead>
                <tr>
                  <th>Motivo</th><th class="text-end">
                    Disputas
                  </th><th class="text-end">
                    Premio revertido
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="c in disputes.by_code" :key="c.code">
                  <td>{{ c.label }}</td>
                  <td class="text-end">
                    {{ c.disputes }}
                  </td>
                  <td class="text-end">
                    {{ c.prize_amount.toFixed(2) }}
                  </td>
                </tr>
              </tbody>
            </table>
            <ul class="small mb-0">
              <li v-for="d in disputes.recent" :key="d.room_code + d.disputed_at">
                {{ d.disputed_at.slice(0, 10) }} · {{ d.title }} ({{ d.room_code }}): {{ d.reason }}
              </li>
            </ul>
          </template>
        </div>
      </div>

      <RetentionBlock :data="retention" :error="errors.retention" />
      <PowerUpsBlock :data="powerups" :error="errors.powerups" />
      <DifficultyBlock :data="difficulty" :error="errors.difficulty" />
      <AntiCheatBlock :data="anticheat" :error="errors.anticheat" />
      <LatencyBlock :data="latency" :error="errors.latency" />
      <PeakHoursBlock :data="peakHours" :error="errors['peak-hours']" />
      <PvpBlock :data="pvp" :error="errors.pvp" />
      <ResponsibleGamingBlock :data="responsibleGaming" :error="errors['responsible-gaming']" />
    </template>
  </div>
</template>
