<script setup lang="ts">
import type { TriviaResponsibleGamingMetrics } from '@js/types/games/trivia/metrics'

defineProps<{ data: TriviaResponsibleGamingMetrics | null; error: string | null }>()
const pct = (n: number | null | undefined): string => (n === null || n === undefined ? '—' : `${n}%`)
</script>

<template>
  <div class="card mb-3">
    <div class="card-header">
      <h5 class="card-title mb-0">
        Juego responsable
      </h5>
    </div>
    <div class="card-body">
      <div v-if="error" class="alert alert-warning mb-0">
        {{ error }}
      </div>
      <template v-else-if="data">
        <p class="small text-muted">
          Los límites de gasto y la autoexclusión son los mismos que en Bingo y frenan las inscripciones de pago de Trivia. Solo se muestran conteos, nunca los montos de un jugador concreto.
        </p>
        <div class="row text-center mb-3">
          <div class="col-6 col-md-3">
            <div class="fs-4 fw-bold">
              {{ data.players_with_limits }}
            </div>
            <div class="small text-muted">
              Jugadores con límites
            </div>
          </div>
          <div class="col-6 col-md-3">
            <div class="fs-4 fw-bold">
              {{ data.self_excluded_now }}
            </div>
            <div class="small text-muted">
              Autoexcluidos ahora
            </div>
          </div>
          <div class="col-6 col-md-3">
            <div class="fs-4 fw-bold">
              {{ data.blocked.total }}
            </div>
            <div class="small text-muted">
              Inscripciones frenadas ({{ data.blocked.users }} jugadores)
            </div>
          </div>
          <div class="col-6 col-md-3">
            <div class="fs-4 fw-bold">
              {{ pct(data.blocked_pct) }}
            </div>
            <div class="small text-muted">
              Frenadas sobre {{ data.blocked.total + data.paid_joins }} intentos de pago
            </div>
          </div>
        </div>
        <div class="row small">
          <div class="col-md-6">
            <table class="table table-sm">
              <thead>
                <tr>
                  <th>Motivo</th><th class="text-end">
                    Frenadas
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr>
                  <td>Superó un límite</td><td class="text-end">
                    {{ data.blocked.by_reason.limit_exceeded }}
                  </td>
                </tr>
                <tr>
                  <td>Autoexclusión</td><td class="text-end">
                    {{ data.blocked.by_reason.self_excluded }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <div class="col-md-6">
            <table class="table table-sm">
              <thead>
                <tr>
                  <th>Límite superado</th><th class="text-end">
                    Frenadas
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr>
                  <td>Diario</td><td class="text-end">
                    {{ data.blocked.by_period.daily }}
                  </td>
                </tr>
                <tr>
                  <td>Semanal</td><td class="text-end">
                    {{ data.blocked.by_period.weekly }}
                  </td>
                </tr>
                <tr>
                  <td>Mensual</td><td class="text-end">
                    {{ data.blocked.by_period.monthly }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
        <p class="small mb-0">
          Importe que no se gastó por estos controles: <strong>${{ data.blocked.amount_usd.toFixed(2) }} USD</strong>.
        </p>
      </template>
    </div>
  </div>
</template>
