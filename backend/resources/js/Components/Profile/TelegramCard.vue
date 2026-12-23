<script setup lang="ts">
import { onMounted } from 'vue'
import { useTelegramLink } from '@js/composables/notifications/useTelegramLink'

const { status, deepLink, busy, error, load, connect, setEnabled, disconnect } = useTelegramLink()

onMounted(load)
</script>

<template>
  <div v-if="status?.available" class="prefs-card">
    <div class="prefs-card-head">
      <span class="prefs-card-icon-wrap prefs-card-icon-wrap--blue">
        <i class="fab fa-telegram-plane" />
      </span>
      <span class="prefs-card-title">Telegram</span>
    </div>
    <div class="prefs-card-body">
      <template v-if="!status.linked">
        <p class="toggle-hint mb-2">
          Recibe en Telegram el aviso de que tu trivia está por empezar y la revisión de tus pagos.
        </p>
        <a
          v-if="deepLink"
          :href="deepLink"
          target="_blank"
          rel="noopener"
          class="save-btn d-inline-block text-decoration-none"
        >
          <i class="fab fa-telegram-plane me-1" /> Abrir Telegram y confirmar
        </a>
        <p v-if="deepLink" class="toggle-hint mt-2 mb-0">
          Toca «Iniciar» en el bot. El enlace vence en 10 minutos; esta pantalla se actualiza sola al terminar.
        </p>
        <button
          v-else
          class="save-btn"
          :disabled="busy"
          @click="connect"
        >
          <i :class="['fas me-1', busy ? 'fa-spinner fa-spin' : 'fa-link']" /> Conectar Telegram
        </button>
      </template>
      <template v-else>
        <p v-if="status.blocked" class="text-danger small mb-2">
          Telegram rechazó los avisos (bloqueaste o borraste el bot). Desconecta y vuelve a conectar para recuperarlos.
        </p>
        <div class="toggle-row" @click="!busy && setEnabled(!status.enabled)">
          <div class="toggle-left">
            <span class="toggle-icon-wrap toggle-icon-wrap--green"><i class="fas fa-bell" /></span>
            <div class="toggle-text">
              <span class="toggle-label">Avisos por Telegram</span>
              <span class="toggle-hint">
                Conectado<template v-if="status.telegram_username"> como @{{ status.telegram_username }}</template>
              </span>
            </div>
          </div>
          <div :class="['toggle-switch', { 'toggle-switch--on': status.enabled && !status.blocked }]">
            <div class="toggle-knob" />
          </div>
        </div>
        <button class="btn btn-link btn-sm text-danger px-0 mt-2" :disabled="busy" @click="disconnect">
          Desconectar Telegram
        </button>
      </template>
      <p v-if="error" class="text-danger small mt-2 mb-0">
        {{ error }}
      </p>
    </div>
  </div>
</template>
