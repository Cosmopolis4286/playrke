<script setup lang="ts">
/**
 * Pestaña «Métricas» de la sala: cartones personalizados/dorados y recargos,
 * LTV de los jugadores y compras rechazadas (venta perdida).
 */
import { watchEffect } from 'vue'
import { useBingoRoomMetrics } from '@js/composables/games/bingo/room/useBingoRoomMetrics'
import { fmt } from '@js/composables/games/bingo/room/useBingoRoomFormatters'
import { channelLabel, formatDuration, funnelSourceLabel, PRIZE_STATUS_LABELS, purchaseAttemptLabel } from '@js/types/games/bingo/report/player-metrics'

const props = defineProps<{ roomKey: string | number; active: boolean }>()

const { loading, error, cards, players, attempts, funnel, stats, nearWins, payouts, configChanges, load } = useBingoRoomMetrics(() => props.roomKey)

watchEffect(() => {
  if (props.active) load()
})

function show(value: unknown): string {
  if (value === null || value === undefined || value === '') return '—'

  return typeof value === 'object' ? JSON.stringify(value) : String(value)
}

function day(value: string | null): string {
  return value ? value.slice(0, 10) : '—'
}
</script>

<template>
  <div class="room-metrics">
    <div v-if="loading" class="text-muted small py-3">
      Cargando métricas…
    </div>
    <div v-else-if="error" class="alert alert-warning py-2 small d-flex justify-content-between">
      <span>{{ error }}</span>
      <button type="button" class="btn btn-sm btn-outline-secondary" @click="load(true)">
        Reintentar
      </button>
    </div>

    <template v-else>
      <!-- Cartones y recargos -->
      <div v-if="cards" class="details-section">
        <h6 class="section-title">
          Cartones y recargos
        </h6>
        <p class="section-hint">
          Recargos de lotes vigentes, en USD con la tasa de cada venta.
        </p>
        <div class="details-grid">
          <div class="detail-item">
            <span class="detail-label">Cartones</span>
            <span class="detail-value">{{ cards.total }}</span>
          </div>
          <div class="detail-item">
            <span class="detail-label">Personalizados</span>
            <span class="detail-value">{{ cards.custom }} ({{ cards.custom_pct }}%)</span>
          </div>
          <div class="detail-item">
            <span class="detail-label">Movieron la libre</span>
            <span class="detail-value">{{ cards.moved_free_space }}</span>
          </div>
          <div class="detail-item">
            <span class="detail-label">Dorados</span>
            <span class="detail-value">{{ cards.special }} ({{ cards.special_pct }}%)</span>
          </div>
          <div class="detail-item">
            <span class="detail-label">Premios con personalizados</span>
            <span class="detail-value">{{ cards.custom_winners }}</span>
          </div>
          <div class="detail-item">
            <span class="detail-label">Recargo personalizar</span>
            <span class="detail-value">{{ fmt.currency(cards.custom_surcharge_usd) }}</span>
          </div>
          <div class="detail-item">
            <span class="detail-label">Recargo dorados</span>
            <span class="detail-value">{{ fmt.currency(cards.special_surcharge_usd) }}</span>
          </div>
          <div class="detail-item highlight">
            <span class="detail-label">Recargos totales</span>
            <span class="detail-value font-weight-bold text-success">{{ fmt.currency(cards.surcharge_total_usd) }}</span>
          </div>
        </div>
      </div>

      <!-- Resumen final de la sala (snapshot al cerrarla) -->
      <div class="details-section">
        <h6 class="section-title">
          Resumen final de la sala
        </h6>
        <p v-if="!stats || stats.occupancy_pct === null && stats.buyers === null" class="text-muted small mb-0">
          Disponible cuando la sala se cierra (o se recalcula, en salas cerradas antes de esta métrica).
        </p>
        <template v-else>
          <p class="section-hint">
            Calculado al cerrar la sala. Montos en USD con la tasa de cada venta.
          </p>
          <div class="details-grid">
            <div class="detail-item">
              <span class="detail-label">Ocupación</span>
              <span class="detail-value">
                {{ stats.occupancy_pct !== null ? stats.occupancy_pct + '%' : 'Sin tope' }}
                <span v-if="stats.capacity_cards" class="text-muted small">({{ stats.total_cards }}/{{ stats.capacity_cards }})</span>
              </span>
            </div>
            <div class="detail-item">
              <span class="detail-label">Compradores</span>
              <span class="detail-value">{{ stats.buyers }} ({{ stats.new_players }} nuevos / {{ stats.returning_players }} recurrentes)</span>
            </div>
            <div class="detail-item">
              <span class="detail-label">Ticket promedio por compra</span>
              <span class="detail-value">{{ fmt.currency(stats.avg_ticket_usd) }}</span>
            </div>
            <div class="detail-item">
              <span class="detail-label">Pagado con bono</span>
              <span class="detail-value">{{ fmt.currency(stats.bonus_used_usd) }}</span>
            </div>
            <div class="detail-item">
              <span class="detail-label">Reembolsado</span>
              <span class="detail-value">{{ fmt.currency(stats.refunded_usd) }}</span>
            </div>
            <div class="detail-item">
              <span class="detail-label">Recargos (personalizar + dorados)</span>
              <span class="detail-value">{{ fmt.currency(stats.surcharge_usd) }}</span>
            </div>
            <div class="detail-item">
              <span class="detail-label">Bolas cantadas</span>
              <span class="detail-value">{{ stats.total_chips_drawn }}</span>
            </div>
            <div class="detail-item">
              <span class="detail-label">Duración del sorteo</span>
              <span class="detail-value">{{ formatDuration(stats.draw_duration_seconds) }}</span>
            </div>
          </div>
        </template>
      </div>

      <!-- Sorteo En Vivo (solo salas con presentador) -->
      <div v-if="stats && (stats.host_balls ?? 0) > 0" class="details-section">
        <h6 class="section-title">
          Sorteo En Vivo
        </h6>
        <p class="section-hint">
          Bolas dadas a mano por el presentador frente a las que eligió el sistema, pausas y avisos.
        </p>
        <div class="details-grid">
          <div class="detail-item">
            <span class="detail-label">Bolas del presentador</span>
            <span class="detail-value">{{ stats.host_balls }} de {{ stats.total_chips_drawn }}</span>
          </div>
          <div class="detail-item">
            <span class="detail-label">Bolas del sistema</span>
            <span class="detail-value">{{ Math.max(0, stats.total_chips_drawn - (stats.host_balls ?? 0)) }}</span>
          </div>
          <div class="detail-item">
            <span class="detail-label">Pausas</span>
            <span class="detail-value">{{ stats.pauses_count }} ({{ formatDuration(stats.paused_seconds) }})</span>
          </div>
          <div class="detail-item">
            <span class="detail-label">Avisos a los jugadores</span>
            <span class="detail-value">{{ stats.announcements_count }}</span>
          </div>
          <div class="detail-item">
            <span class="detail-label">Bolas deshechas</span>
            <span class="detail-value">{{ stats.undone_balls ?? 0 }}</span>
          </div>
        </div>
        <p class="text-muted small mt-2 mb-0">
          El número de espectadores del stream no está disponible: el video se incrusta desde YouTube, Twitch o Vimeo.
        </p>
      </div>

      <!-- Cuasi-ganadores -->
      <div v-if="nearWins" class="details-section">
        <h6 class="section-title">
          Cuasi-ganadores
        </h6>
        <p class="section-hint">
          Jugadores a una sola ficha de ganar cuando se declaró el ganador de la ronda (sin contar a quien ganó).
        </p>
        <p v-if="!nearWins.players" class="text-muted small mb-0">
          Sin datos todavía (se registran al declararse un ganador).
        </p>
        <template v-else>
          <div class="details-grid">
            <div class="detail-item">
              <span class="detail-label">Jugadores cerca</span>
              <span class="detail-value">{{ nearWins.players }}</span>
            </div>
            <div class="detail-item">
              <span class="detail-label">Cartones a 1 ficha</span>
              <span class="detail-value">{{ nearWins.cards }}</span>
            </div>
            <div class="detail-item">
              <span class="detail-label">Fichas cantadas al ganar</span>
              <span class="detail-value">{{ nearWins.avg_balls_drawn }}</span>
            </div>
            <div class="detail-item">
              <span class="detail-label">Volvieron a comprar</span>
              <span class="detail-value">{{ nearWins.bought_again }} ({{ nearWins.bought_again_pct }}%)</span>
            </div>
          </div>
          <table class="table table-sm mt-2 mb-0">
            <thead>
              <tr>
                <th>Jugador</th><th class="text-end">
                  Rondas
                </th><th class="text-end">
                  Cartones
                </th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="p in nearWins.top_players" :key="p.username">
                <td>{{ p.username }}</td><td class="text-end">
                  {{ p.rounds }}
                </td><td class="text-end">
                  {{ p.cards }}
                </td>
              </tr>
            </tbody>
          </table>
        </template>
      </div>

      <!-- Pago de premios -->
      <div v-if="payouts" class="details-section">
        <h6 class="section-title">
          Pago de premios
        </h6>
        <p class="section-hint">
          Tiempo desde que se declara el premio hasta que se acredita, y premios que siguen sin pagarse.
        </p>
        <div class="details-grid">
          <div class="detail-item">
            <span class="detail-label">Premios pagados</span>
            <span class="detail-value">{{ payouts.paid_prizes }} ({{ fmt.currency(payouts.paid_usd) }})</span>
          </div>
          <div class="detail-item">
            <span class="detail-label">Tiempo medio de pago</span>
            <span class="detail-value">{{ formatDuration(payouts.avg_seconds_to_pay) }}</span>
          </div>
          <div class="detail-item">
            <span class="detail-label">Pago más lento</span>
            <span class="detail-value">{{ formatDuration(payouts.max_seconds_to_pay) }}</span>
          </div>
          <div v-for="(n, status) in payouts.by_status" :key="status" class="detail-item">
            <span class="detail-label">{{ PRIZE_STATUS_LABELS[status] ?? status }}</span>
            <span class="detail-value">{{ n }}</span>
          </div>
        </div>
        <table v-if="payouts.unpaid_oldest.length" class="table table-sm mt-2 mb-0">
          <thead>
            <tr>
              <th>Sin pagar</th><th>Estado</th><th class="text-end">
                Monto
              </th><th class="text-end">
                Antigüedad
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="u in payouts.unpaid_oldest" :key="u.prize_id">
              <td>{{ u.username ?? '—' }}</td>
              <td>{{ PRIZE_STATUS_LABELS[u.status] ?? u.status }}</td>
              <td class="text-end">
                {{ fmt.currency(u.usd_amount) }}
              </td>
              <td class="text-end">
                {{ formatDuration(u.age_seconds) }}
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- Cambios de configuración -->
      <div v-if="configChanges" class="details-section">
        <h6 class="section-title">
          Cambios de configuración
        </h6>
        <p class="section-hint">
          Quién cambió qué y cuándo, con el valor anterior y el nuevo. «Con ventas» = se editó con cartones ya vendidos.
        </p>
        <p v-if="!configChanges.total" class="text-muted small mb-0">
          Sin cambios registrados desde la creación.
        </p>
        <template v-else>
          <p class="small mb-2">
            {{ configChanges.total }} cambio(s), {{ configChanges.after_sales }} con ventas.
          </p>
          <div v-for="c in configChanges.items" :key="c.id" class="mb-2">
            <div class="small fw-semibold">
              {{ day(c.created_at) }} · {{ c.username ?? 'sistema' }}
              <span v-if="c.had_sales" class="badge bg-warning text-dark ms-1">Con ventas</span>
            </div>
            <table class="table table-sm mb-0">
              <tbody>
                <tr v-for="ch in c.changes" :key="ch.field">
                  <td>{{ ch.field }}</td>
                  <td class="text-muted">
                    {{ show(ch.from) }}
                  </td>
                  <td>→ {{ show(ch.to) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </template>
      </div>

      <!-- Embudo: visita → compra -->
      <div v-if="funnel" class="details-section">
        <h6 class="section-title">
          Embudo de la sala
        </h6>
        <p class="section-hint">
          Jugadores que vieron la sala y cuántos compraron. Cuenta visitas desde que se registran.
        </p>
        <div class="details-grid">
          <div class="detail-item">
            <span class="detail-label">Visitaron</span>
            <span class="detail-value">{{ funnel.funnel.visitors }}</span>
          </div>
          <div class="detail-item">
            <span class="detail-label">Compraron</span>
            <span class="detail-value">{{ funnel.funnel.buyers }}</span>
          </div>
          <div class="detail-item">
            <span class="detail-label">No compraron</span>
            <span class="detail-value">{{ funnel.funnel.not_bought }}</span>
          </div>
          <div class="detail-item highlight">
            <span class="detail-label">Conversión</span>
            <span class="detail-value font-weight-bold">{{ funnel.funnel.conversion_pct }}%</span>
          </div>
          <div class="detail-item">
            <span class="detail-label">Hasta la 1.ª compra</span>
            <span class="detail-value">{{ funnel.funnel.avg_minutes_to_purchase != null ? funnel.funnel.avg_minutes_to_purchase + ' min' : '—' }}</span>
          </div>
        </div>

        <div v-if="funnel.funnel.by_source.length" class="table-responsive mt-2">
          <table class="table table-sm mb-0">
            <thead>
              <tr>
                <th>Origen</th><th class="text-right">
                  Visitaron
                </th><th class="text-right">
                  Compraron
                </th><th class="text-right">
                  Conversión
                </th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="s in funnel.funnel.by_source" :key="s.source">
                <td>{{ funnelSourceLabel(s.source) }}</td>
                <td class="text-right">
                  {{ s.visitors }}
                </td>
                <td class="text-right">
                  {{ s.buyers }}
                </td>
                <td class="text-right">
                  {{ s.conversion_pct }}%
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <!-- Canal de compra -->
      <div v-if="funnel" class="details-section">
        <h6 class="section-title">
          Canal de compra
        </h6>
        <p class="section-hint">
          Ventas vigentes por canal, en USD.
        </p>
        <div v-if="funnel.channels.by_channel.length" class="table-responsive">
          <table class="table table-sm mb-0">
            <thead>
              <tr>
                <th>Canal</th><th class="text-right">
                  Compras
                </th><th class="text-right">
                  Cartones
                </th><th class="text-right">
                  Monto
                </th><th class="text-right">
                  %
                </th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="c in funnel.channels.by_channel" :key="c.channel">
                <td>{{ channelLabel(c.channel) }}</td>
                <td class="text-right">
                  {{ c.lots }}
                </td>
                <td class="text-right">
                  {{ c.cards }}
                </td>
                <td class="text-right">
                  {{ fmt.currency(c.amount_usd) }}
                </td>
                <td class="text-right">
                  {{ c.pct }}%
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <p v-else class="text-muted small mb-0">
          Sin ventas en esta sala.
        </p>
        <p v-if="funnel.channels.shared_ips > 0" class="small text-warning mt-2 mb-0">
          <i class="fas fa-triangle-exclamation" /> {{ funnel.channels.shared_ips }} IP(s) con compras de 3 o más jugadores distintos.
        </p>
      </div>

      <!-- Jugadores (LTV) -->
      <div v-if="players" class="details-section">
        <h6 class="section-title">
          Jugadores
        </h6>
        <p class="section-hint">
          Gasto con billetera menos premios generados. Montos en USD.
        </p>
        <div class="details-grid">
          <div class="detail-item">
            <span class="detail-label">Jugadores que compraron</span>
            <span class="detail-value">{{ players.summary.players }}</span>
          </div>
          <div class="detail-item">
            <span class="detail-label">Nuevos / recurrentes</span>
            <span class="detail-value">{{ players.summary.new_players }} / {{ players.summary.returning_players }}</span>
          </div>
          <div class="detail-item">
            <span class="detail-label">Gasto total</span>
            <span class="detail-value">{{ fmt.currency(players.summary.spent_usd) }}</span>
          </div>
          <div class="detail-item">
            <span class="detail-label">Gasto promedio</span>
            <span class="detail-value">{{ fmt.currency(players.summary.avg_spent_usd) }}</span>
          </div>
          <div class="detail-item">
            <span class="detail-label">Premios generados</span>
            <span class="detail-value">{{ fmt.currency(players.summary.prize_usd) }}</span>
          </div>
          <div class="detail-item highlight">
            <span class="detail-label">Neto (gasto − premios)</span>
            <span class="detail-value font-weight-bold" :class="players.summary.net_usd >= 0 ? 'text-success' : 'text-danger'">
              {{ fmt.currency(players.summary.net_usd) }}
            </span>
          </div>
        </div>

        <div v-if="players.top_players.length" class="table-responsive mt-2">
          <table class="table table-sm mb-0">
            <thead>
              <tr>
                <th>Jugador</th><th class="text-right">
                  Cartones
                </th><th class="text-right">
                  Gasto
                </th>
                <th class="text-right">
                  Premios
                </th><th class="text-right">
                  Neto
                </th><th>Primera</th><th>Última</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="p in players.top_players" :key="p.user_id">
                <td>{{ p.username }}</td>
                <td class="text-right">
                  {{ p.cards }}
                </td>
                <td class="text-right">
                  {{ fmt.currency(p.spent_usd) }}
                </td>
                <td class="text-right">
                  {{ fmt.currency(p.prize_usd) }}
                </td>
                <td class="text-right" :class="p.net_usd >= 0 ? 'text-success' : 'text-danger'">
                  {{ fmt.currency(p.net_usd) }}
                </td>
                <td>{{ day(p.first_purchase_at) }}</td>
                <td>{{ day(p.last_purchase_at) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <p v-else class="text-muted small mb-0 mt-2">
          Aún no hay compras con billetera en esta sala.
        </p>
      </div>

      <!-- Compras rechazadas -->
      <div v-if="attempts" class="details-section">
        <h6 class="section-title">
          Compras rechazadas
        </h6>
        <p class="section-hint">
          Intentos que no se concretaron, por motivo. «Recuperados» son jugadores que luego sí compraron.
        </p>
        <div class="details-grid">
          <div class="detail-item">
            <span class="detail-label">Intentos</span>
            <span class="detail-value">{{ attempts.total }}</span>
          </div>
          <div class="detail-item">
            <span class="detail-label">Jugadores afectados</span>
            <span class="detail-value">{{ attempts.users }}</span>
          </div>
          <div class="detail-item">
            <span class="detail-label">Recuperados</span>
            <span class="detail-value">{{ attempts.recovered_users }}</span>
          </div>
        </div>

        <div v-if="attempts.by_code.length" class="table-responsive mt-2">
          <table class="table table-sm mb-0">
            <thead>
              <tr>
                <th>Motivo</th><th class="text-right">
                  Intentos
                </th><th class="text-right">
                  Jugadores
                </th><th class="text-right">
                  %
                </th><th>Último</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="r in attempts.by_code" :key="r.error_code">
                <td>{{ purchaseAttemptLabel(r.error_code) }}</td>
                <td class="text-right">
                  {{ r.attempts }}
                </td>
                <td class="text-right">
                  {{ r.users }}
                </td>
                <td class="text-right">
                  {{ r.pct }}%
                </td>
                <td>{{ day(r.last_at) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <p v-else class="text-muted small mb-0 mt-2">
          Sin compras rechazadas en esta sala.
        </p>
      </div>
    </template>
  </div>
</template>
