<script setup lang="ts">
import type { TriviaPvpMetrics } from '@js/types/games/trivia/metrics'

defineProps<{ data: TriviaPvpMetrics | null; error: string | null }>()
const pct = (n: number | null | undefined): string => (n === null || n === undefined ? '—' : `${n}%`)
const secs = (n: number | null | undefined): string => (n === null || n === undefined ? '—' : `${n} s`)
const REASONS: Record<string, string> = {
  insufficient_funds: 'Saldo insuficiente',
  limit_exceeded: 'Límite de juego responsable',
  no_wallet: 'Sin billetera',
  start_failed: 'No pudo empezar'
}
</script>

<template>
  <div class="card mb-3">
    <div class="card-header">
      <h5 class="card-title mb-0">
        Partida rápida PvP
      </h5>
    </div>
    <div class="card-body">
      <div v-if="error" class="alert alert-warning mb-0">
        {{ error }}
      </div>
      <template v-else-if="data">
        <p v-if="!data.enabled" class="small text-muted">
          El PvP está desactivado (<code>TRIVIA_PVP_ENABLED</code>); se muestran los datos históricos del rango.
        </p>
        <div class="row text-center mb-3">
          <div class="col-6 col-md-3">
            <div class="fs-4 fw-bold">
              {{ data.searching_now }}
            </div>
            <div class="small text-muted">
              Buscando ahora
            </div>
          </div>
          <div class="col-6 col-md-3">
            <div class="fs-4 fw-bold">
              {{ pct(data.tickets.fill_pct) }}
            </div>
            <div class="small text-muted">
              Búsquedas que terminan en partida ({{ data.tickets.matched }} de {{ data.tickets.total }})
            </div>
          </div>
          <div class="col-6 col-md-3">
            <div class="fs-4 fw-bold">
              {{ secs(data.wait_seconds.avg) }}
            </div>
            <div class="small text-muted">
              Espera media
            </div>
          </div>
          <div class="col-6 col-md-3">
            <div class="fs-4 fw-bold">
              {{ secs(data.wait_seconds.p90) }}
            </div>
            <div class="small text-muted">
              Espera p90
            </div>
          </div>
        </div>

        <div class="row small">
          <div class="col-md-6">
            <table class="table table-sm">
              <thead>
                <tr>
                  <th>Mesa</th><th class="text-end">
                    Mesas
                  </th><th class="text-end">
                    Jugadores
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="row in data.by_size" :key="row.size">
                  <td>{{ row.size }} jugadores</td>
                  <td class="text-end">
                    {{ row.tables }}
                  </td>
                  <td class="text-end">
                    {{ row.players }}
                  </td>
                </tr>
                <tr v-if="data.by_size.length === 0">
                  <td colspan="3" class="text-muted">
                    Sin mesas en el rango.
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <div class="col-md-6">
            <table class="table table-sm">
              <thead>
                <tr>
                  <th>Moneda</th><th class="text-end">
                    Mesas
                  </th><th class="text-end">
                    Cobrado
                  </th><th class="text-end">
                    Premios
                  </th><th class="text-end">
                    Casa
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="row in data.money" :key="row.currency">
                  <td>{{ row.currency }}</td>
                  <td class="text-end">
                    {{ row.tables }}
                  </td>
                  <td class="text-end">
                    {{ row.collected.toFixed(2) }}
                  </td>
                  <td class="text-end">
                    {{ row.paid_out.toFixed(2) }}
                  </td>
                  <td class="text-end">
                    {{ row.house.toFixed(2) }}
                  </td>
                </tr>
                <tr v-if="data.money.length === 0">
                  <td colspan="5" class="text-muted">
                    Sin partidas cerradas en el rango.
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <p class="small mb-1">
          Búsquedas vencidas: <strong>{{ data.tickets.expired }}</strong> · canceladas: <strong>{{ data.tickets.cancelled }}</strong> · fallidas: <strong>{{ data.tickets.failed }}</strong> · jugadores en retos entre amigos: <strong>{{ data.tickets.challenge_matched }}</strong>
        </p>
        <ul v-if="Object.keys(data.fail_reasons).length > 0" class="small mb-1">
          <li v-for="(n, reason) in data.fail_reasons" :key="reason">
            {{ REASONS[reason] ?? reason }}: {{ n }}
          </li>
        </ul>
        <p class="small mb-0">
          <template v-if="data.abuse.length === 0">
            Sin señales de abuso en partidas PvP del rango.
          </template>
          <template v-else>
            Señales de abuso en PvP:
            <span v-for="a in data.abuse" :key="a.signal" class="badge bg-warning text-dark me-1">{{ a.signal }}: {{ a.flags }} ({{ a.users }} jug.)</span>
          </template>
        </p>
      </template>
    </div>
  </div>
</template>
