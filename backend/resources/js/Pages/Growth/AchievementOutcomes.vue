<script setup lang="ts">
import PageHeader from '@js/Components/Common/PageHeader/PageHeader.vue'
import { crumbs } from '@js/Components/Common/Breadcrumb/breadcrumbs'
/** Logros: cuántos jugadores desbloquea cada uno, cuáles nadie alcanza y el XP repartido. */
import { computed, onMounted, ref } from 'vue'
import { useAchievementOutcomes } from '@js/composables/growth/useAchievementOutcomes'

defineProps<{ title?: string }>()

const iso = (d: Date): string => d.toISOString().slice(0, 10)
const from = ref(iso(new Date(Date.now() - 29 * 86400000)))
const to = ref(iso(new Date()))
const invalidRange = computed(() => !!from.value && !!to.value && from.value > to.value)

const { data, loading, error, load } = useAchievementOutcomes()
const reload = (): Promise<void> => (invalidRange.value ? Promise.resolve() : load(from.value, to.value))
const pct = (n: number | null): string => (n === null ? '—' : `${n}%`)

onMounted(reload)
</script>

<template>
  <div class="container-fluid">
    <PageHeader
      icon="fa-trophy"
      title="Logros"
      :breadcrumb-items="crumbs('Crecimiento', 'Logros')"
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
    <div v-else-if="error" class="alert alert-warning">
      {{ error }}
    </div>
    <template v-else-if="data">
      <div class="row text-center mb-3">
        <div class="col-6 col-md-3">
          <h4>{{ data.totals.unlocked_in_range }}</h4><p class="mb-0 small">
            Desbloqueos en el rango
          </p>
        </div>
        <div class="col-6 col-md-3">
          <h4>{{ data.totals.xp_granted_in_range }}</h4><p class="mb-0 small">
            XP repartido
          </p>
        </div>
        <div class="col-6 col-md-3">
          <h4>{{ data.totals.users_with_any }} / {{ data.players }}</h4><p class="mb-0 small">
            Jugadores con algún logro
          </p>
        </div>
        <div class="col-6 col-md-3">
          <h4 :class="data.totals.never_unlocked ? 'text-danger' : ''">
            {{ data.totals.never_unlocked }}
          </h4><p class="mb-0 small">
            Logros que nadie ha logrado
          </p>
        </div>
      </div>

      <table class="table table-sm">
        <thead>
          <tr>
            <th>Logro</th><th>Categoría</th><th class="text-end">
              XP
            </th><th class="text-end">
              Desbloqueados
            </th><th class="text-end">
              % jugadores
            </th><th class="text-end">
              En el rango
            </th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="a in data.achievements" :key="a.code" :class="{ 'text-muted': !a.is_active }">
            <td>{{ a.name }} <span v-if="a.is_hidden" class="badge bg-secondary">oculto</span><span v-if="!a.is_active" class="badge bg-secondary ms-1">inactivo</span></td>
            <td>{{ a.category }}</td>
            <td class="text-end">
              {{ a.xp_reward }}
            </td>
            <td class="text-end">
              {{ a.unlocked }}
            </td>
            <td class="text-end">
              {{ pct(a.unlocked_pct) }}
            </td>
            <td class="text-end">
              {{ a.unlocked_in_range }}
            </td>
          </tr>
        </tbody>
      </table>
      <p class="small text-muted">
        Avisos de logro sin ver por los jugadores: {{ data.totals.unseen_backlog }}.
      </p>
    </template>
  </div>
</template>
