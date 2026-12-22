<script setup lang="ts">
/**
 * Seguridad de cuentas (administración): accesos y fallos, cambios de credenciales,
 * versión de términos aceptada, y el historial de un usuario concreto.
 */
import { computed, onMounted, ref } from 'vue'
import { useAccountSecurity } from '@js/composables/security/useAccountSecurity'
import { CONSENT_SOURCE_LABELS, DEVICE_LABELS } from '@js/types/security/account-security'

defineProps<{ title?: string }>()

const today = new Date()
const iso = (d: Date): string => d.toISOString().slice(0, 10)
const from = ref(iso(new Date(today.getTime() - 29 * 86400000)))
const to = ref(iso(today))
const username = ref('')

const { overview, userDetail, loading, userLoading, error, userError, loadOverview, loadUser } = useAccountSecurity()
const invalidRange = computed(() => !!from.value && !!to.value && from.value > to.value)

onMounted(() => loadOverview(from.value, to.value))

function reload(): void {
  if (!invalidRange.value) loadOverview(from.value, to.value)
}

function when(value: string | null): string {
  return value ? value.replace('T', ' ').slice(0, 16) : '—'
}
</script>

<template>
  <div class="container-fluid">
    <h4 class="mb-3">
      Seguridad de cuentas
    </h4>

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
    <template v-else-if="overview">
      <div class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            Accesos
          </h5>
        </div>
        <div class="card-body">
          <div class="row text-center">
            <div class="col-6 col-md-3">
              <h4 class="text-success">
                {{ overview.logins.ok }}
              </h4><p class="mb-0">
                Inicios de sesión ({{ overview.logins.users }} usuarios)
              </p>
            </div>
            <div class="col-6 col-md-3">
              <h4 :class="overview.logins.failed ? 'text-danger' : 'text-muted'">
                {{ overview.logins.failed }}
              </h4><p class="mb-0">
                Intentos fallidos
              </p>
            </div>
            <div class="col-6 col-md-3">
              <h4 class="text-warning">
                {{ overview.logins.new_ip }}
              </h4><p class="mb-0">
                Accesos desde una IP nueva
              </p>
            </div>
            <div class="col-6 col-md-3">
              <h4 class="text-info">
                {{ overview.logins.ips }}
              </h4><p class="mb-0">
                IP distintas
              </p>
            </div>
          </div>

          <div v-if="overview.failed_by_ip.length" class="table-responsive mt-3">
            <table class="table table-sm">
              <thead>
                <tr>
                  <th>IP con fallos</th><th class="text-end">
                    Fallos
                  </th><th class="text-end">
                    Cuentas
                  </th><th>Último</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="r in overview.failed_by_ip" :key="r.ip">
                  <td>
                    {{ r.ip }}
                    <span v-if="r.suspicious" class="badge bg-danger ms-1">Revisar</span>
                  </td>
                  <td class="text-end">
                    {{ r.failures }}
                  </td>
                  <td class="text-end">
                    {{ r.accounts }}
                  </td>
                  <td>{{ when(r.last_at) }}</td>
                </tr>
              </tbody>
            </table>
          </div>

          <div v-if="overview.failed_by_account.length" class="table-responsive mt-2">
            <table class="table table-sm">
              <thead>
                <tr>
                  <th>Cuenta con fallos</th><th class="text-end">
                    Fallos
                  </th><th class="text-end">
                    IP distintas
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="r in overview.failed_by_account" :key="r.username">
                  <td>
                    {{ r.username }}
                    <span v-if="r.suspicious" class="badge bg-danger ms-1">Revisar</span>
                  </td>
                  <td class="text-end">
                    {{ r.failures }}
                  </td>
                  <td class="text-end">
                    {{ r.ips }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </div>

      <div class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            Cambios de credenciales
          </h5>
        </div>
        <div class="card-body">
          <div class="row text-center">
            <div v-for="c in overview.credentials" :key="c.event" class="col-6 col-md-4 mb-2">
              <h5 :class="c.count ? '' : 'text-muted'">
                {{ c.count }}
              </h5><p class="mb-0 small">
                {{ c.label }}
              </p>
            </div>
          </div>
        </div>
      </div>

      <div class="card mb-3">
        <div class="card-header">
          <h5 class="card-title mb-0">
            Términos de uso
          </h5>
        </div>
        <div class="card-body">
          <p class="mb-2">
            Versión vigente: <strong>{{ overview.consent.current_version ?? '—' }}</strong> ·
            {{ overview.consent.on_current }} de {{ overview.consent.users }} usuarios la aceptaron ({{ overview.consent.pct_on_current }}%) ·
            {{ overview.consent.accepted_in_range }} aceptaciones en el rango.
          </p>
          <span v-for="v in overview.consent.by_version" :key="v.version" class="badge bg-secondary me-2">
            v{{ v.version }}: {{ v.users }}
          </span>
        </div>
      </div>
    </template>

    <div class="card mb-3">
      <div class="card-header">
        <h5 class="card-title mb-0">
          Historial de un usuario
        </h5>
      </div>
      <div class="card-body">
        <form class="row g-2 mb-3" @submit.prevent="username.trim() && loadUser(username)">
          <div class="col-8 col-md-4">
            <input
              v-model="username"
              type="text"
              class="form-control"
              placeholder="Nombre de usuario exacto"
            >
          </div>
          <div class="col-4 col-md-2">
            <button type="submit" class="btn btn-outline-primary w-100" :disabled="userLoading || !username.trim()">
              Buscar
            </button>
          </div>
        </form>
        <div v-if="userError" class="alert alert-warning py-2">
          {{ userError }}
        </div>
        <template v-if="userDetail">
          <p class="mb-2">
            <strong>{{ userDetail.user.username }}</strong> · {{ userDetail.user.status }}
          </p>
          <div class="table-responsive">
            <table class="table table-sm">
              <thead>
                <tr>
                  <th>Fecha</th><th>Evento</th><th>IP</th><th>Dispositivo</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(e, i) in userDetail.events" :key="i">
                  <td>{{ when(e.at) }}</td>
                  <td>
                    {{ e.label }}
                    <span v-if="e.is_new_ip" class="badge bg-warning text-dark ms-1">IP nueva</span>
                  </td>
                  <td>{{ e.ip ?? '—' }}</td>
                  <td>{{ e.device ? DEVICE_LABELS[e.device] ?? e.device : '—' }}</td>
                </tr>
              </tbody>
            </table>
          </div>
          <h6 class="mt-3">
            Términos aceptados
          </h6>
          <p v-if="!userDetail.consents.length" class="text-muted small">
            Sin aceptaciones registradas.
          </p>
          <ul v-else class="small mb-0">
            <li v-for="(c, i) in userDetail.consents" :key="i">
              v{{ c.version ?? '—' }} · {{ when(c.at) }} · {{ c.ip ?? 'sin IP' }} · {{ CONSENT_SOURCE_LABELS[c.source ?? ''] ?? c.source ?? '—' }}
            </li>
          </ul>
        </template>
      </div>
    </div>
  </div>
</template>
