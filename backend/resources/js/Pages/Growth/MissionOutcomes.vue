<script setup lang="ts">
import PageHeader from '@js/Components/Common/PageHeader/PageHeader.vue'
import { crumbs } from '@js/Components/Common/Breadcrumb/breadcrumbs'
/** Misiones diarias: cuántos jugadores las empiezan y completan, tiempo medio y XP repartido. */
import { computed, onMounted, ref } from 'vue'
import { useMissionOutcomes } from '@js/composables/growth/useMissionOutcomes'

defineProps<{ title?: string }>()

const iso = (d: Date): string => d.toISOString().slice(0, 10)
const from = ref(iso(new Date(Date.now() - 29 * 86400000)))
const to = ref(iso(new Date()))
const invalidRange = computed(() => !!from.value && !!to.value && from.value > to.value)

const { data, loading, error, load } = useMissionOutcomes()
const reload = (): Promise<void> => (invalidRange.value ? Promise.resolve() : load(from.value, to.value))
const pct = (n: number | null): string => (n === null ? '—' : `${n}%`)
const mins = (n: number | null): string => (n === null ? '—' : `${n} min`)

onMounted(reload)
</script>

<template>
  <div class="container-fluid">
    <PageHeader
      icon="fa-tasks"
      title="Misiones diarias"
      :breadcrumb-items="crumbs('Crecimiento', 'Misiones diarias')"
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
        <div class="col-4">
          <h4>{{ data.totals.players }}</h4><p class="mb-0 small">
            Jugadores con misiones
          </p>
        </div>
        <div class="col-4">
          <h4>{{ data.totals.completed }}</h4><p class="mb-0 small">
            Misiones completadas
          </p>
        </div>
        <div class="col-4">
          <h4>{{ data.totals.xp_granted }}</h4><p class="mb-0 small">
            XP repartido
          </p>
        </div>
      </div>

      <table class="table table-sm">
        <thead>
          <tr>
            <th>Misión</th><th class="text-end">
              Objetivo
            </th><th class="text-end">
              XP
            </th><th class="text-end">
              Empezadas
            </th><th class="text-end">
              Completadas
            </th><th class="text-end">
              % completado
            </th><th class="text-end">
              Tiempo medio
            </th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="m in data.missions" :key="m.code" :class="{ 'text-muted': !m.is_active }">
            <td>{{ m.name }} <span v-if="!m.is_active" class="badge bg-secondary">inactiva</span></td>
            <td class="text-end">
              {{ m.target }}
            </td>
            <td class="text-end">
              {{ m.xp_reward }}
            </td>
            <td class="text-end">
              {{ m.started }}
            </td>
            <td class="text-end">
              {{ m.completed }}
            </td>
            <td class="text-end">
              {{ pct(m.completion_pct) }}
            </td>
            <td class="text-end">
              {{ mins(m.avg_minutes_to_complete) }}
            </td>
          </tr>
        </tbody>
      </table>
    </template>
  </div>
</template>
