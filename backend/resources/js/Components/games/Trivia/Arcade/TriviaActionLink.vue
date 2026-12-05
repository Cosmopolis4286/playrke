<script setup lang="ts">
import { Link } from '@inertiajs/vue3'

/** Botón de acción de pantalla completa que navega con Inertia. */
withDefaults(defineProps<{
  href: string
  variant?: 'primary' | 'secondary' | 'ghost'
}>(), {
  variant: 'secondary'
})

const VARIANTS = {
  primary: 'bg-gradient-to-r from-blue-600 to-sky-500 py-4 text-lg font-black shadow-lg shadow-blue-500/30 hover:brightness-110',
  secondary: 'border-2 border-sky-500/40 bg-[#06103d] py-3 font-bold hover:bg-[#0a1a5c]',
  ghost: 'border-[1px] border-slate-500/30 py-3 font-semibold text-slate-400 hover:bg-white/5 hover:text-white'
} as const
</script>

<template>
  <Link
    :href="href"
    class="block w-full rounded-xl text-center transition focus:outline-none focus-visible:ring-2 focus-visible:ring-cyan-300"
    :class="VARIANTS[variant]"
  >
    <slot />
  </Link>
</template>
