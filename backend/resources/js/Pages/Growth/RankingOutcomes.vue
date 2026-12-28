<script setup lang="ts">
import PageHeader from '@js/Components/Common/PageHeader/PageHeader.vue'
import { crumbs } from '@js/Components/Common/Breadcrumb/breadcrumbs'
/** Rankings: jugadores clasificados por ranking, distribución de habilidad, partidas aplicadas por día y caché. */
import { onMounted } from 'vue'
import { useRankingOutcomes } from '@js/composables/growth/useRankingOutcomes'

defineProps<{ title?: string }>()

const { data, loading, error, load } = useRankingOutcomes()
onMounted(load)
</script>

<template>
  <div class="container-fluid">
    <PageHeader
      icon="fa-ranking-star"
      title="Rankings"
      :breadcrumb-items="crumbs('Crecimiento', 'Rankings')"
    />

    <div v-if="loading" class="text-muted">
      Cargando…
    </div>
    <div v-else-if="error" class="alert alert-warning">
      {{ error }}
    </div>
    <template v-else-if="data">
      <div class="row text-center mb-3">
        <div class="col-6 col-md-3">
          <h4>{{ data.trivia.ranked_players }}</h4><p class="mb-0 small">
            Trivia clasificados (≥ {{ data.trivia.min_games }} partidas)
          </p>
        </div>
        <div class="col-6 col-md-3">
          <h4>{{ data.stop.ranked_players }} / {{ data.stop.players_with_stats }}</h4><p class="mb-0 small">
            Stop clasificados (≥ {{ data.stop.min_games }})
          </p>
        </div>
        <div class="col-6 col-md-3">
          <h4>{{ data.skill.ranked }} / {{ data.skill.rated }}</h4><p class="mb-0 small">
            Habilidad clasificados (≥ {{ data.skill.min_games }})
          </p>
        </div>
        <div class="col-6 col-md-3">
          <h4>{{ data.winners_week.players }}</h4><p class="mb-0 small">
            Ganadores en 7 días ({{ data.winners_week.events }} premios)
          </p>
        </div>
      </div>

      <div class="row">
        <div class="col-md-6">
          <h6>Distribución por tier (rating máx. {{ data.skill.top_rating }})</h6>
          <table class="table table-sm">
            <tbody>
              <tr v-for="t in data.skill.tiers" :key="t.tier">
                <td>{{ t.tier }}</td><td class="text-end">
                  {{ t.players }} jugadores
                </td><td class="text-end">
                  prom. {{ t.avg_rating }}
                </td>
              </tr>
            </tbody>
          </table>
          <h6>Partidas aplicadas al rating (30 días)</h6>
          <p class="small">
            <span v-for="d in data.skill.applications_by_day" :key="d.day" class="badge bg-secondary me-1">{{ d.day }}: {{ d.games }}</span>
            <span v-if="data.skill.applications_by_day.length === 0" class="text-muted">Sin partidas todavía.</span>
          </p>
        </div>
        <div class="col-md-6">
          <h6>Estado de la caché</h6>
          <table class="table table-sm">
            <tbody>
              <tr v-for="c in data.caches" :key="c.name">
                <td>{{ c.name }}</td>
                <td class="text-end">
                  <span :class="c.cached ? 'badge bg-success' : 'badge bg-secondary'">{{ c.cached ? 'en caché' : 'vacía' }}</span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </template>
  </div>
</template>
