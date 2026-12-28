<script setup lang="ts">
import PageHeader from '@js/Components/Common/PageHeader/PageHeader.vue'
import { crumbs } from '@js/Components/Common/Breadcrumb/breadcrumbs'
/** Texto libre: usernames que no cumplen la regla, peticiones normalizadas por día y límites de longitud. */
import { onMounted } from 'vue'
import { useTextSafety } from '@js/composables/growth/useTextSafety'

defineProps<{ title?: string }>()

const { data, loading, error, load } = useTextSafety()
onMounted(load)

const LABELS: Record<string, string> = {
  username: 'Nombre de usuario',
  person_name: 'Nombre y apellido',
  title: 'Títulos',
  description: 'Descripciones',
  note: 'Notas',
  reason: 'Razones',
  bio: 'Biografía',
  live_message: 'Mensaje en vivo (presentador)'
}
</script>

<template>
  <div class="container-fluid">
    <PageHeader
      icon="fa-shield-alt"
      title="Texto libre"
      :breadcrumb-items="crumbs('Crecimiento', 'Texto libre')"
    />

    <div v-if="loading" class="text-muted">
      Cargando…
    </div>
    <div v-else-if="error" class="alert alert-warning">
      {{ error }}
    </div>
    <template v-else-if="data">
      <div class="row text-center mb-3">
        <div class="col-6 col-md-4">
          <h4>{{ data.usernames.total }}</h4><p class="mb-0 small">
            Usuarios
          </p>
        </div>
        <div class="col-6 col-md-4">
          <h4 :class="data.usernames.non_compliant > 0 ? 'text-warning' : ''">
            {{ data.usernames.non_compliant }} ({{ data.usernames.non_compliant_pct }}%)
          </h4><p class="mb-0 small">
            Usernames fuera de la regla actual
          </p>
        </div>
        <div class="col-12 col-md-4">
          <h4>{{ data.notification_data_string_max }}</h4><p class="mb-0 small">
            Tope de caracteres por texto en notificaciones
          </p>
        </div>
      </div>

      <div class="row">
        <div class="col-md-6">
          <h6>Peticiones con texto limpiado (invisibles o control)</h6>
          <table class="table table-sm">
            <thead>
              <tr>
                <th>Día</th><th class="text-end">
                  Peticiones
                </th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="d in data.normalized_by_day" :key="d.date">
                <td>{{ d.date }}</td><td class="text-end">
                  {{ d.normalized }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <div class="col-md-6">
          <h6>Límites de longitud</h6>
          <table class="table table-sm">
            <tbody>
              <tr v-for="(n, k) in data.limits" :key="k">
                <td>{{ LABELS[k] ?? k }}</td><td class="text-end">
                  {{ n }}
                </td>
              </tr>
            </tbody>
          </table>
          <template v-if="data.usernames.sample.length">
            <h6>Últimos usernames fuera de la regla</h6>
            <p class="small text-muted mb-1">
              Siguen funcionando; solo deben cumplir la regla si los cambian.
            </p>
            <ul class="small">
              <li v-for="u in data.usernames.sample" :key="u">
                {{ u }}
              </li>
            </ul>
          </template>
        </div>
      </div>
    </template>
  </div>
</template>
