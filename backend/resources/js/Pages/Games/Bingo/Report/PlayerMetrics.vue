<script setup lang="ts">
import Breadcrumb from '@js/Components/Common/Breadcrumb/Breadcrumb.vue'
import { crumbs } from '@js/Components/Common/Breadcrumb/breadcrumbs'
/**
 * Reporte global (administración): valor de los jugadores (LTV) y ventas
 * perdidas por compras rechazadas, con rango de fechas.
 */
import { computed, onMounted, ref } from 'vue'
import backendClient from '@js/plugins/axios'
import { fmt } from '@js/composables/games/bingo/room/useBingoRoomFormatters'
import { channelLabel, formatDuration, funnelSourceLabel, PRIZE_STATUS_LABELS, purchaseAttemptLabel, type GlobalPlayerMetrics } from '@js/types/games/bingo/report/player-metrics'

defineProps<{ title?: string }>()

const today = new Date()
const monthAgo = new Date(today.getTime() - 29 * 86400000)
const iso = (d: Date): string => d.toISOString().slice(0, 10)

const from = ref(iso(monthAgo))
const to = ref(iso(today))
const loading = ref(false)
const error = ref<string | null>(null)
const data = ref<GlobalPlayerMetrics | null>(null)

const unpaidTotal = computed(() => {
  const st = data.value?.payouts.by_status
  return st ? st.waiting + st.processing + st.suspended + st.disputed : 0
})
const invalidRange = computed(() => !!from.value && !!to.value && from.value > to.value)

async function load(): Promise<void> {
  if (invalidRange.value) return
  loading.value = true
  error.value = null
  try {
    const res = await backendClient.get<GlobalPlayerMetrics>('/bingo/player-metrics-data', {
      params: { from: from.value, to: to.value }
    })
    data.value = res.data
  } catch {
    error.value = 'No se pudo cargar el reporte.'
  } finally {
    loading.value = false
  }
}

function day(value: string | null): string {
  return value ? value.slice(0, 10) : '—'
}

onMounted(load)
</script>

<template>
  <div>
    <Breadcrumb class="mb-2" :items="crumbs('Bingo', 'Reportes', 'Métricas de jugadores')" />
    <div class="card mb-3">
      <div class="card-body d-flex flex-wrap align-items-end" style="gap: 12px">
        <div>
          <label class="small mb-1" for="pm-from">Desde</label>
          <input
            id="pm-from"
            v-model="from"
            type="date"
            class="form-control form-control-sm"
            :max="to"
          >
        </div>
        <div>
          <label class="small mb-1" for="pm-to">Hasta</label>
          <input
            id="pm-to"
            v-model="to"
            type="date"
            class="form-control form-control-sm"
            :min="from"
          >
        </div>
        <button
          type="button"
          class="btn btn-sm btn-primary"
          :disabled="loading || invalidRange"
          @click="load"
        >
          {{ loading ? 'Cargando…' : 'Aplicar' }}
        </button>
        <small v-if="invalidRange" class="text-danger">La fecha inicial debe ser anterior a la final.</small>
      </div>
    </div>

    <div v-if="error" class="alert alert-warning">
      {{ error }}
    </div>

    <template v-if="data">
      <div class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            Jugadores (LTV)
          </h5>
        </div>
        <div class="card-body">
          <div class="row text-center">
            <div class="col-6 col-md-3">
              <h4 class="text-primary">
                {{ data.summary.players }}
              </h4><p class="mb-0">
                Jugadores que compraron
              </p>
            </div>
            <div class="col-6 col-md-3">
              <h4 class="text-success">
                {{ fmt.currency(data.summary.spent_usd) }}
              </h4><p class="mb-0">
                Gasto total
              </p>
            </div>
            <div class="col-6 col-md-3">
              <h4 class="text-info">
                {{ fmt.currency(data.summary.avg_spent_usd) }}
              </h4><p class="mb-0">
                Gasto promedio
              </p>
            </div>
            <div class="col-6 col-md-3">
              <h4 :class="data.summary.net_usd >= 0 ? 'text-success' : 'text-danger'">
                {{ fmt.currency(data.summary.net_usd) }}
              </h4>
              <p class="mb-0">
                Neto (gasto − premios)
              </p>
            </div>
          </div>

          <div v-if="data.top_players.length" class="table-responsive mt-3">
            <table class="table table-sm">
              <thead>
                <tr>
                  <th>Jugador</th><th class="text-right">
                    Salas
                  </th><th class="text-right">
                    Cartones
                  </th>
                  <th class="text-right">
                    Gasto
                  </th><th class="text-right">
                    Premios
                  </th><th class="text-right">
                    Neto
                  </th>
                  <th>Primera compra</th><th>Última</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="p in data.top_players" :key="p.user_id">
                  <td>{{ p.username }}</td>
                  <td class="text-right">
                    {{ p.rooms }}
                  </td>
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
            <small class="text-muted">Top 50 por gasto en el rango (según su última compra).</small>
          </div>
          <p v-else class="text-muted mt-3 mb-0">
            Sin compras con billetera en el rango.
          </p>
        </div>
      </div>

      <div class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            Cuasi-ganadores y pago de premios
          </h5>
        </div>
        <div class="card-body">
          <div class="row text-center">
            <div class="col-6 col-md-3">
              <h4 class="text-primary">
                {{ data.near_wins.players }}
              </h4><p class="mb-0">
                Jugadores a 1 ficha de ganar
              </p>
            </div>
            <div class="col-6 col-md-3">
              <h4 class="text-info">
                {{ data.near_wins.bought_again_pct }}%
              </h4><p class="mb-0">
                Volvieron a comprar
              </p>
            </div>
            <div class="col-6 col-md-3">
              <h4 class="text-success">
                {{ formatDuration(data.payouts.avg_seconds_to_pay) }}
              </h4><p class="mb-0">
                Tiempo medio de pago ({{ data.payouts.paid_prizes }} premios)
              </p>
            </div>
            <div class="col-6 col-md-3">
              <h4 :class="unpaidTotal ? 'text-danger' : 'text-muted'">
                {{ unpaidTotal }}
              </h4><p class="mb-0">
                Premios sin pagar
              </p>
            </div>
          </div>
          <table v-if="data.payouts.unpaid_oldest.length" class="table table-sm mt-3 mb-0">
            <thead>
              <tr>
                <th>Jugador</th><th>Estado</th><th class="text-end">
                  Monto
                </th><th class="text-end">
                  Antigüedad
                </th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="u in data.payouts.unpaid_oldest" :key="u.prize_id">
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
      </div>

      <div class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            Juego responsable y cambios de configuración
          </h5>
        </div>
        <div class="card-body">
          <div class="row text-center">
            <div class="col-6 col-md-3">
              <h4 class="text-primary">
                {{ data.responsible_gaming.players_with_limits }}
              </h4><p class="mb-0">
                Jugadores con límites o pausa
              </p>
            </div>
            <div class="col-6 col-md-3">
              <h4 class="text-info">
                {{ data.responsible_gaming.self_excluded_now }}
              </h4><p class="mb-0">
                Autoexcluidos ahora
              </p>
            </div>
            <div class="col-6 col-md-3">
              <h4 class="text-warning">
                {{ data.responsible_gaming.blocked_by_limit + data.responsible_gaming.blocked_by_exclusion }}
              </h4><p class="mb-0">
                Compras frenadas por límites
              </p>
            </div>
            <div class="col-6 col-md-3">
              <h4 :class="data.config_changes.after_sales ? 'text-danger' : 'text-muted'">
                {{ data.config_changes.after_sales }} / {{ data.config_changes.total }}
              </h4><p class="mb-0">
                Cambios de sala con ventas / total
              </p>
            </div>
          </div>
          <p class="text-muted small mt-2 mb-0">
            Límites: {{ data.responsible_gaming.with_daily }} diario · {{ data.responsible_gaming.with_weekly }} semanal · {{ data.responsible_gaming.with_monthly }} mensual.
            Autoexclusiones en el rango: {{ data.responsible_gaming.self_excluded_in_range }}.
          </p>
        </div>
      </div>

      <div class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            Salas cerradas en el rango
          </h5>
        </div>
        <div class="card-body">
          <p v-if="!data.rooms.rooms" class="text-muted mb-0">
            Ninguna sala cerró en el rango.
          </p>
          <template v-else>
            <div class="row text-center">
              <div class="col-6 col-md-3">
                <h4 class="text-primary">
                  {{ data.rooms.rooms }}
                </h4><p class="mb-0">
                  Salas
                </p>
              </div>
              <div class="col-6 col-md-3">
                <h4 class="text-info">
                  {{ data.rooms.avg_occupancy_pct !== null ? data.rooms.avg_occupancy_pct + '%' : '—' }}
                </h4>
                <p class="mb-0">
                  Ocupación media
                </p>
              </div>
              <div class="col-6 col-md-3">
                <h4 class="text-success">
                  {{ fmt.currency(data.rooms.avg_ticket_usd) }}
                </h4><p class="mb-0">
                  Ticket promedio
                </p>
              </div>
              <div class="col-6 col-md-3">
                <h4>{{ data.rooms.new_players }} / {{ data.rooms.returning_players }}</h4><p class="mb-0">
                  Nuevos / recurrentes
                </p>
              </div>
            </div>
            <div class="row text-center mt-3">
              <div class="col-6 col-md-3">
                <h5>{{ fmt.currency(data.rooms.bonus_used_usd) }}</h5><p class="mb-0">
                  Pagado con bono
                </p>
              </div>
              <div class="col-6 col-md-3">
                <h5>{{ fmt.currency(data.rooms.refunded_usd) }}</h5><p class="mb-0">
                  Reembolsado
                </p>
              </div>
              <div class="col-6 col-md-3">
                <h5>{{ fmt.currency(data.rooms.surcharge_usd) }}</h5><p class="mb-0">
                  Recargos
                </p>
              </div>
            </div>
            <div v-if="data.rooms.live_rooms > 0" class="mt-3">
              <h6>Sorteo En Vivo</h6>
              <p class="mb-0">
                {{ data.rooms.live_rooms }} sala(s) con presentador · {{ data.rooms.host_balls }} de {{ data.rooms.total_chips }} bolas dadas a mano ·
                {{ data.rooms.pauses_count }} pausa(s) ({{ formatDuration(data.rooms.paused_seconds) }}) · {{ data.rooms.announcements_count }} aviso(s) · {{ data.rooms.undone_balls }} bola(s) deshecha(s)
              </p>
            </div>
          </template>
        </div>
      </div>

      <div class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            Embudo (visita → compra)
          </h5>
        </div>
        <div class="card-body">
          <div class="row text-center">
            <div class="col-6 col-md-3">
              <h4 class="text-primary">
                {{ data.funnel.visitors }}
              </h4><p class="mb-0">
                Visitaron una sala
              </p>
            </div>
            <div class="col-6 col-md-3">
              <h4 class="text-success">
                {{ data.funnel.buyers }}
              </h4><p class="mb-0">
                Compraron
              </p>
            </div>
            <div class="col-6 col-md-3">
              <h4 class="text-info">
                {{ data.funnel.conversion_pct }}%
              </h4><p class="mb-0">
                Conversión
              </p>
            </div>
            <div class="col-6 col-md-3">
              <h4>{{ data.funnel.avg_minutes_to_purchase != null ? data.funnel.avg_minutes_to_purchase + ' min' : '—' }}</h4>
              <p class="mb-0">
                Hasta la 1.ª compra
              </p>
            </div>
          </div>
          <table v-if="data.funnel.by_source.length" class="table table-sm mt-3">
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
              <tr v-for="s in data.funnel.by_source" :key="s.source">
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
          <p v-else class="text-muted mt-3 mb-0">
            Sin visitas registradas en el rango.
          </p>
        </div>
      </div>

      <div class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            Canal de compra y señales de fraude
          </h5>
        </div>
        <div class="card-body">
          <table v-if="data.channels.by_channel.length" class="table table-sm">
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
              <tr v-for="c in data.channels.by_channel" :key="c.channel">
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
          <p v-else class="text-muted mb-0">
            Sin ventas en el rango.
          </p>

          <h6 class="mt-3">
            IPs compartidas (3+ jugadores)
          </h6>
          <table v-if="data.channels.shared_ip_detail.length" class="table table-sm">
            <thead>
              <tr>
                <th>IP</th><th class="text-right">
                  Jugadores
                </th><th class="text-right">
                  Compras
                </th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="r in data.channels.shared_ip_detail" :key="r.ip">
                <td>{{ r.ip }}</td>
                <td class="text-right">
                  {{ r.users }}
                </td>
                <td class="text-right">
                  {{ r.lots }}
                </td>
              </tr>
            </tbody>
          </table>
          <p v-else class="text-muted mb-0">
            Ninguna IP compartida en el rango.
          </p>
          <small class="text-muted">Una IP compartida no implica fraude (oficinas, redes móviles); es solo una señal a revisar. Las IPs se muestran enmascaradas.</small>
        </div>
      </div>

      <div class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            Ventas perdidas (compras rechazadas)
          </h5>
        </div>
        <div class="card-body">
          <div class="row text-center">
            <div class="col-4">
              <h4 class="text-danger">
                {{ data.attempts.total }}
              </h4><p class="mb-0">
                Intentos rechazados
              </p>
            </div>
            <div class="col-4">
              <h4 class="text-warning">
                {{ data.attempts.users }}
              </h4><p class="mb-0">
                Jugadores afectados
              </p>
            </div>
            <div class="col-4">
              <h4 class="text-success">
                {{ data.attempts.recovered_users }}
              </h4><p class="mb-0">
                Recuperados
              </p>
            </div>
          </div>

          <div class="row mt-3">
            <div class="col-md-6">
              <h6>Por motivo</h6>
              <table v-if="data.attempts.by_code.length" class="table table-sm">
                <thead>
                  <tr>
                    <th>Motivo</th><th class="text-right">
                      Intentos
                    </th><th class="text-right">
                      Jugadores
                    </th><th class="text-right">
                      %
                    </th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="r in data.attempts.by_code" :key="r.error_code">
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
                  </tr>
                </tbody>
              </table>
              <p v-else class="text-muted mb-0">
                Sin rechazos en el rango.
              </p>
            </div>
            <div class="col-md-6">
              <h6>Salas con más rechazos</h6>
              <table v-if="data.attempts_by_room.length" class="table table-sm">
                <thead>
                  <tr>
                    <th>Sala</th><th class="text-right">
                      Intentos
                    </th><th class="text-right">
                      Jugadores
                    </th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="r in data.attempts_by_room" :key="r.room_id">
                    <td>{{ r.room }}</td>
                    <td class="text-right">
                      {{ r.attempts }}
                    </td>
                    <td class="text-right">
                      {{ r.users }}
                    </td>
                  </tr>
                </tbody>
              </table>
              <p v-else class="text-muted mb-0">
                Sin datos.
              </p>
            </div>
          </div>
        </div>
      </div>
    </template>
  </div>
</template>
