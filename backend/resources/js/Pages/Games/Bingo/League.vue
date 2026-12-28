<script setup lang="ts">
/** Liga semanal de Bingo: top 20 de la semana (por salas ganadas y jugadas) y tu racha de días jugando. Solo usernames. */
import { onMounted } from 'vue'
import { useBingoLeague } from '@js/composables/games/bingo/history/useBingoLeague'

defineProps<{ title?: string }>()

const { data, loading, error, load } = useBingoLeague()
onMounted(load)
</script>

<template>
  <div class="container-fluid">
    <h4 class="mb-3">
      Liga semanal de Bingo
    </h4>

    <div v-if="loading" class="text-muted">
      Cargando…
    </div>
    <div v-else-if="error" class="alert alert-warning">
      {{ error }}
    </div>
    <template v-else-if="data">
      <div class="row text-center mb-3">
        <div class="col-6 col-md-3">
          <h4>{{ data.me.streak_days }}</h4><p class="mb-0 small">
            Días seguidos jugando
          </p>
        </div>
        <div class="col-6 col-md-3">
          <h4>{{ data.me.rooms_played }}</h4><p class="mb-0 small">
            Salas esta semana
          </p>
        </div>
        <div class="col-6 col-md-3">
          <h4>{{ data.me.rooms_won }}</h4><p class="mb-0 small">
            Salas ganadas
          </p>
        </div>
        <div class="col-6 col-md-3">
          <h4>{{ data.me.cards }}</h4><p class="mb-0 small">
            Cartones
          </p>
        </div>
      </div>

      <p class="small text-muted">
        La semana empieza el lunes. Se ordena por salas ganadas y, a igualdad, por salas jugadas.
      </p>

      <table class="table table-sm">
        <thead>
          <tr>
            <th>#</th><th>Jugador</th><th class="text-end">
              Ganadas
            </th><th class="text-end">
              Jugadas
            </th><th class="text-end">
              Cartones
            </th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="data.top.length === 0">
            <td colspan="5" class="text-muted text-center">
              Aún no hay partidas esta semana.
            </td>
          </tr>
          <tr v-for="r in data.top" :key="r.position" :class="{ 'table-active': r.is_me }">
            <td>{{ r.position }}</td>
            <td>{{ r.username }}<span v-if="r.is_me"> (tú)</span></td>
            <td class="text-end">
              {{ r.rooms_won }}
            </td>
            <td class="text-end">
              {{ r.rooms_played }}
            </td>
            <td class="text-end">
              {{ r.cards }}
            </td>
          </tr>
        </tbody>
      </table>
    </template>
  </div>
</template>
