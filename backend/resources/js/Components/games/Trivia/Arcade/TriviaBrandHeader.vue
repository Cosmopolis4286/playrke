<script setup lang="ts">
/** Marca del juego: "El Poder del Saber · Donde solo los mejores ganan". */

// Imagen servida desde public/: enlace dinámico para que Vite no intente empaquetarla.
const logoSrc = '/img/pds.png'
</script>

<template>
  <header class="flex justify-center px-2">
    <img
      :src="logoSrc"
      alt="El Poder del Saber — Donde solo los mejores ganan"
      class="h-auto w-full max-w-[32rem] select-none drop-shadow-[0_0_18px_rgba(37,99,235,0.45)]"
      draggable="false"
    >
  </header>
</template>
