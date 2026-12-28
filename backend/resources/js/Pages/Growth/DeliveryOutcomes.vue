<script setup lang="ts">
import PageHeader from '@js/Components/Common/PageHeader/PageHeader.vue'
import { crumbs } from '@js/Components/Common/Breadcrumb/breadcrumbs'
/** Entregas de correo y push (últimos 30 días): por tipo, dominios, jobs fallidos y avisos de configuración. */
import { onMounted } from 'vue'
import { useDeliveryOutcomes } from '@js/composables/growth/useDeliveryOutcomes'

defineProps<{ title?: string }>()

const { data, loading, error, load } = useDeliveryOutcomes()
onMounted(load)
</script>

<template>
  <div class="container-fluid">
    <PageHeader
      icon="fa-paper-plane"
      title="Entregas de correo y push"
      :breadcrumb-items="crumbs('Crecimiento', 'Entregas de correo y push')"
    />

    <div v-if="loading" class="text-muted">
      Cargando…
    </div>
    <div v-else-if="error" class="alert alert-warning">
      {{ error }}
    </div>
    <template v-else-if="data">
      <div v-for="w in data.config.warnings" :key="w" class="alert alert-danger">
        {{ w }}
      </div>

      <div class="row text-center mb-3">
        <div class="col-6 col-md-3">
          <h4>{{ data.config.mailer }}</h4><p class="mb-0 small">
            Mailer activo
          </p>
        </div>
        <div class="col-6 col-md-3">
          <h4 :class="data.queue.failed_jobs > data.queue.failed_alert_threshold ? 'text-danger' : ''">
            {{ data.queue.failed_jobs }}
          </h4><p class="mb-0 small">
            Jobs fallidos (en cola: {{ data.queue.pending_jobs }})
          </p>
        </div>
        <div class="col-6 col-md-3">
          <h4>{{ data.push.configured ? 'Activo' : 'Sin claves' }}</h4><p class="mb-0 small">
            Web Push
          </p>
        </div>
        <div class="col-6 col-md-3">
          <h4>{{ data.push.subscriptions }}</h4><p class="mb-0 small">
            Navegadores suscritos ({{ data.push.users }} usuarios)
          </p>
        </div>
      </div>

      <div class="row">
        <div class="col-md-7">
          <h6>Por tipo (30 días)</h6>
          <table class="table table-sm">
            <thead>
              <tr>
                <th>Canal</th><th>Tipo</th><th class="text-end">
                  Enviados
                </th><th class="text-end">
                  Fallidos
                </th><th class="text-end">
                  Caducados
                </th><th class="text-end">
                  % entrega
                </th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="r in data.by_type" :key="r.channel + r.type">
                <td>{{ r.channel }}</td><td>{{ r.type }}</td>
                <td class="text-end">
                  {{ r.sent }}
                </td><td class="text-end">
                  {{ r.failed }}
                </td><td class="text-end">
                  {{ r.expired }}
                </td>
                <td class="text-end">
                  {{ r.delivery_pct ?? '—' }}
                </td>
              </tr>
              <tr v-if="data.by_type.length === 0">
                <td colspan="6" class="text-muted">
                  Sin entregas registradas todavía.
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <div class="col-md-5">
          <h6>Dominios de destino (correo)</h6>
          <p class="small">
            <span v-for="d in data.top_domains" :key="d.domain" class="badge bg-secondary me-1">{{ d.domain }}: {{ d.sent }}</span>
            <span v-if="data.top_domains.length === 0" class="text-muted">—</span>
          </p>
          <h6>Correos por día</h6>
          <p class="small">
            <span
              v-for="d in data.mail_by_day"
              :key="d.day"
              class="badge me-1"
              :class="d.failed > 0 ? 'bg-warning text-dark' : 'bg-secondary'"
            >{{ d.day }}: {{ d.sent }}<template v-if="d.failed"> / {{ d.failed }} fallidos</template></span>
          </p>
        </div>
      </div>
    </template>
  </div>
</template>
