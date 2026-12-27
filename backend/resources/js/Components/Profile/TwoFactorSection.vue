<template>
  <section class="sec-section">
    <div class="sec-section-head">
      <div class="sec-icon-wrap sec-icon-wrap--info">
        <i class="fas fa-mobile-alt" />
      </div>
      <div>
        <h4 class="sec-section-title">
          Verificación en dos pasos (2FA)
        </h4>
        <p class="sec-section-desc">
          <template v-if="enabled">
            Activa. Al iniciar sesión te pediremos un código de tu app autenticadora. Códigos de recuperación disponibles: {{ recoveryLeft }}.
          </template>
          <template v-else>
            Añade una capa extra: además de la contraseña, un código de 6 dígitos de una app como Google Authenticator o Authy.
            <strong v-if="required"> Tu rol la exige.</strong>
          </template>
        </p>
      </div>
    </div>

    <span class="status-badge" :class="enabled ? 'status-badge--success' : 'status-badge--muted'">
      <i :class="['fas me-1', enabled ? 'fa-shield-alt' : 'fa-shield']" />
      {{ enabled ? '2FA activado' : 'Desactivado' }}
    </span>

    <!-- Códigos recién generados: se muestran UNA vez -->
    <div v-if="recoveryCodes.length" class="tf-box">
      <p class="tf-warn">
        Guarda estos códigos en un lugar seguro. Cada uno sirve una sola vez si pierdes tu móvil. No volverán a mostrarse.
      </p>
      <ul class="tf-codes">
        <li v-for="c in recoveryCodes" :key="c">
          {{ c }}
        </li>
      </ul>
      <button class="sec-btn sec-btn--ghost" @click="recoveryCodes = []">
        Ya los guardé
      </button>
    </div>

    <!-- Paso de configuración -->
    <div v-else-if="setup" class="tf-box">
      <p>1. Escanea el QR con tu app autenticadora (o escribe la clave a mano).</p>
      <img :src="setup.qr" alt="Código QR para la app autenticadora" class="tf-qr">
      <p class="tf-secret">
        Clave: <code>{{ setup.secret }}</code>
      </p>
      <p>2. Escribe el código de 6 dígitos que muestra la app.</p>
      <div class="tf-row">
        <input
          v-model="code"
          class="tf-input"
          inputmode="numeric"
          maxlength="6"
          placeholder="000000"
          autocomplete="one-time-code"
          @keyup.enter="confirm"
        >
        <button class="sec-btn sec-btn--primary" :disabled="busy || code.length !== 6" @click="confirm">
          Activar
        </button>
        <button class="sec-btn sec-btn--ghost" :disabled="busy" @click="setup = null">
          Cancelar
        </button>
      </div>
    </div>

    <!-- Acciones -->
    <div v-else-if="!enabled" class="tf-box">
      <div class="tf-row">
        <input
          v-model="password"
          type="password"
          class="tf-input"
          placeholder="Tu contraseña actual"
          autocomplete="current-password"
          @keyup.enter="start"
        >
        <button class="sec-btn sec-btn--primary" :disabled="busy || !password" @click="start">
          Configurar 2FA
        </button>
      </div>
    </div>

    <div v-else class="tf-box">
      <p>Para desactivar 2FA o generar códigos de recuperación nuevos, confirma con tu contraseña y un código actual (o uno de recuperación).</p>
      <div class="tf-row">
        <input
          v-model="password"
          type="password"
          class="tf-input"
          placeholder="Contraseña actual"
          autocomplete="current-password"
        >
        <input
          v-model="code"
          class="tf-input"
          placeholder="Código"
          maxlength="32"
          autocomplete="one-time-code"
        >
      </div>
      <div class="tf-row">
        <button class="sec-btn sec-btn--ghost" :disabled="busy || !password || !code" @click="regenerate">
          Nuevos códigos de recuperación
        </button>
        <button class="sec-btn sec-btn--warning" :disabled="busy || !password || !code" @click="disable">
          Desactivar 2FA
        </button>
      </div>
    </div>
  </section>
</template>

<script setup lang="ts">
import { onMounted, ref } from 'vue'
import backendClient from '@js/plugins/axios'
import { showToast } from '@js/utils/toastNotify'

const enabled = ref(false)
const required = ref(false)
const recoveryLeft = ref(0)
const busy = ref(false)
const password = ref('')
const code = ref('')
const setup = ref<{ secret: string; qr: string } | null>(null)
const recoveryCodes = ref<string[]>([])

const errorMessage = (e: any, fallback: string): string =>
  e?.response?.data?.message ?? e?.response?.data?.errors?.current_password?.[0] ?? fallback

const load = async (): Promise<void> => {
  try {
    const { data } = await backendClient.get('/profile/two-factor')
    enabled.value = !!data.enabled
    required.value = !!data.required
    recoveryLeft.value = data.recovery_codes_left ?? 0
  } catch {
    /* el estado se queda como estaba */
  }
}

const run = async (fn: () => Promise<void>, fallback: string): Promise<void> => {
  if (busy.value) return
  busy.value = true
  try {
    await fn()
  } catch (e: any) {
    showToast(errorMessage(e, fallback), 'error')
  } finally {
    busy.value = false
  }
}

const start = () => run(async () => {
  const { data } = await backendClient.post('/profile/two-factor/setup', { current_password: password.value })
  setup.value = { secret: data.secret, qr: data.qr }
  password.value = ''
  code.value = ''
}, 'No se pudo iniciar la configuración.')

const confirm = () => run(async () => {
  const { data } = await backendClient.post('/profile/two-factor/confirm', { code: code.value })
  recoveryCodes.value = data.recovery_codes ?? []
  setup.value = null
  code.value = ''
  showToast('Verificación en dos pasos activada.', 'success')
  await load()
}, 'El código no es válido.')

const disable = () => run(async () => {
  await backendClient.delete('/profile/two-factor', { data: { current_password: password.value, code: code.value } })
  password.value = ''
  code.value = ''
  showToast('Verificación en dos pasos desactivada.', 'success')
  await load()
}, 'No se pudo desactivar.')

const regenerate = () => run(async () => {
  const { data } = await backendClient.post('/profile/two-factor/recovery-codes', { current_password: password.value, code: code.value })
  recoveryCodes.value = data.recovery_codes ?? []
  password.value = ''
  code.value = ''
  await load()
}, 'No se pudieron generar los códigos.')

onMounted(load)
</script>

<style scoped>
.tf-box { margin-top: 12px; display: flex; flex-direction: column; gap: 10px; }
.tf-row { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
.tf-input { padding: 8px 10px; border-radius: 8px; border: 1px solid var(--ds-border); background: var(--ds-surface-2); color: var(--ds-text-1); min-width: 180px; }
.tf-qr { width: 200px; height: 200px; background: #fff; padding: 6px; border-radius: 8px; }
.tf-secret code { word-break: break-all; }
.tf-warn { color: var(--ds-warning, #b7791f); font-weight: 600; }
.tf-codes { list-style: none; padding: 0; display: grid; grid-template-columns: repeat(2, minmax(120px, 1fr)); gap: 6px; font-family: monospace; }
</style>
