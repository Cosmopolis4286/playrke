<script setup lang="ts">
/** Actividad reciente de la cuenta: accesos, cambios de credenciales y términos aceptados. */
import { onMounted } from 'vue'
import { useAccountActivity } from '@js/composables/security/useAccountActivity'
import { CONSENT_SOURCE_LABELS, DEVICE_LABELS } from '@js/types/security/account-security'

const { activity, loading, error, load } = useAccountActivity()

onMounted(load)

function when(value: string | null): string {
  return value ? value.replace('T', ' ').slice(0, 16) : '—'
}
</script>

<template>
  <section class="sec-section">
    <div class="sec-section-head">
      <div class="sec-icon-wrap">
        <i class="fas fa-history" />
      </div>
      <div>
        <h4 class="sec-section-title">
          Actividad de tu cuenta
        </h4>
        <p class="sec-section-desc">
          Accesos y cambios de seguridad recientes. Si ves algo que no reconoces, cambia tu contraseña.
        </p>
      </div>
    </div>
    <p v-if="loading" class="text-muted">
      Cargando…
    </p>
    <p v-else-if="error" class="text-warning">
      {{ error }}
    </p>
    <template v-else-if="activity">
      <p v-if="!activity.events.length" class="text-muted">
        Todavía no hay actividad registrada.
      </p>
      <ul v-else class="activity-list">
        <li v-for="(e, i) in activity.events" :key="i">
          <strong>{{ e.label }}</strong>
          <span v-if="e.is_new_ip" class="badge bg-warning text-dark ms-1">IP nueva</span>
          <div class="text-muted small">
            {{ when(e.at) }} · {{ e.ip ?? 'IP desconocida' }}<template v-if="e.device">
              · {{ DEVICE_LABELS[e.device] ?? e.device }}
            </template>
          </div>
        </li>
      </ul>
      <div v-if="activity.consents.length" class="mt-3">
        <strong class="small">Términos aceptados</strong>
        <ul class="activity-list">
          <li v-for="(c, i) in activity.consents" :key="i" class="small">
            Versión {{ c.version ?? '—' }} · {{ when(c.at) }} · {{ CONSENT_SOURCE_LABELS[c.source ?? ''] ?? c.source ?? '—' }}
          </li>
        </ul>
      </div>
    </template>
  </section>
</template>

<style scoped>
.activity-list { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 8px; }
</style>
