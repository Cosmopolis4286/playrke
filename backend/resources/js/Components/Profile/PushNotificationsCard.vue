<script setup lang="ts">
import { onMounted } from 'vue'
import { usePushNotifications } from '@js/composables/notifications/usePushNotifications'

const { available, subscribed, denied, busy, error, load, enable, disable } = usePushNotifications()

onMounted(load)
</script>

<template>
  <div v-if="available" class="prefs-card">
    <div class="prefs-card-head">
      <span class="prefs-card-icon-wrap prefs-card-icon-wrap--blue">
        <i class="fas fa-bell" />
      </span>
      <span class="prefs-card-title">Notificaciones del navegador</span>
    </div>
    <div class="prefs-card-body">
      <p class="toggle-hint mb-2">
        Recibe un aviso en este dispositivo cuando tu trivia está por empezar o se revisa tu pago, aunque tengas la pestaña cerrada.
      </p>
      <p v-if="denied" class="text-danger small mb-2">
        El navegador tiene bloqueadas las notificaciones de este sitio. Permítelas en la configuración del sitio y vuelve a intentarlo.
      </p>
      <div class="toggle-row" @click="!busy && !denied && (subscribed ? disable() : enable())">
        <div class="toggle-left">
          <span class="toggle-icon-wrap toggle-icon-wrap--green"><i class="fas fa-desktop" /></span>
          <div class="toggle-text">
            <span class="toggle-label">Avisos en este dispositivo</span>
            <span class="toggle-hint">{{ subscribed ? 'Activados' : 'Desactivados' }}</span>
          </div>
        </div>
        <div :class="['toggle-switch', { 'toggle-switch--on': subscribed }]">
          <div class="toggle-knob" />
        </div>
      </div>
      <p v-if="error" class="text-danger small mt-2 mb-0">
        {{ error }}
      </p>
    </div>
  </div>
</template>
