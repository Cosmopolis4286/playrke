<script setup lang="ts">
import { Head } from '@inertiajs/vue3'

/**
 * Enlace de jugador externo vencido (410). El comprador no tiene cuenta, así
 * que esta pantalla es su única guía: a quién pedir un enlace nuevo.
 */
defineProps<{
  contact: string | null
  soldBy: string | null
}>()
</script>

<template>
  <Head title="Enlace vencido" />
  <main class="ele">
    <section class="ele__card" role="alert">
      <i class="fas fa-clock ele__icon" aria-hidden="true" />
      <h1 class="ele__title">Este enlace ya venció</h1>
      <p class="ele__text">
        Por seguridad, los enlaces de juego tienen una vigencia limitada.
        <template v-if="contact">
          Pídele uno nuevo a <strong>{{ contact }}</strong><template v-if="soldBy && soldBy !== contact"> (te atendió {{ soldBy }})</template>.
        </template>
        <template v-else>Pídele uno nuevo a quien te vendió los cartones.</template>
      </p>
      <p class="ele__hint">Tus cartones y premios siguen registrados a tu nombre.</p>
    </section>
  </main>
</template>

<style scoped>
.ele {
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 100vh;
  padding: 24px 16px;
  background: #0b1020;
  color: #e5e7eb;
}
.ele__card {
  width: 100%;
  max-width: 420px;
  padding: 28px 24px;
  border: 1px solid rgba(255, 255, 255, 0.12);
  border-radius: 16px;
  background: rgba(255, 255, 255, 0.05);
  text-align: center;
}
.ele__icon { font-size: 2rem; color: #fbbf24; }
.ele__title { margin: 12px 0 8px; font-size: 1.35rem; }
.ele__text { margin: 0 0 12px; line-height: 1.5; }
.ele__hint { margin: 0; font-size: 0.85rem; opacity: 0.7; }
</style>
