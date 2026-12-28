<script setup lang="ts">
import { onMounted } from 'vue'
import { useEmailPreference } from '@js/composables/notifications/useEmailPreference'

const { pref, busy, error, load, setEnabled } = useEmailPreference()

onMounted(load)
</script>

<template>
  <div v-if="pref" class="prefs-card">
    <div class="prefs-card-head">
      <span class="prefs-card-icon-wrap prefs-card-icon-wrap--blue">
        <i class="fas fa-envelope" />
      </span>
      <span class="prefs-card-title">Avisos por correo</span>
    </div>
    <div class="prefs-card-body">
      <div class="toggle-row" @click="!busy && setEnabled(!pref.enabled)">
        <div class="toggle-left">
          <span class="toggle-icon-wrap toggle-icon-wrap--green"><i class="fas fa-at" /></span>
          <div class="toggle-text">
            <span class="toggle-label">Recibir avisos por correo</span>
            <span class="toggle-hint">Permisos por expirar o expirados. Los correos de verificación y de recuperación de contraseña se envían siempre.</span>
          </div>
        </div>
        <div :class="['toggle-switch', { 'toggle-switch--on': pref.enabled }]">
          <div class="toggle-knob" />
        </div>
      </div>
      <p v-if="error" class="text-danger small mt-2 mb-0">
        {{ error }}
      </p>
    </div>
  </div>
</template>
