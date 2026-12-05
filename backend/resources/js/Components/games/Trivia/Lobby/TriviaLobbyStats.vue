<script setup lang="ts">
/** Resumen del lobby: salas totales, esperando y jugando. */
defineProps<{
  total: number
  waiting: number
  playing: number
}>()
</script>

<template>
  <dl class="flex items-center justify-center gap-6">
    <div class="text-center">
      <dd class="text-2xl font-black tabular-nums">
        {{ total }}
      </dd>
      <dt class="text-[10px] font-bold uppercase tracking-wide text-slate-400">
        Salas
      </dt>
    </div>
    <div class="h-8 w-px bg-sky-500/30" aria-hidden="true" />
    <div class="text-center">
      <dd class="text-2xl font-black tabular-nums text-emerald-400">
        {{ waiting }}
      </dd>
      <dt class="text-[10px] font-bold uppercase tracking-wide text-emerald-300/80">
        Esperando
      </dt>
    </div>
    <div class="h-8 w-px bg-sky-500/30" aria-hidden="true" />
    <div class="text-center">
      <dd class="text-2xl font-black tabular-nums text-sky-400">
        {{ playing }}
      </dd>
      <dt class="text-[10px] font-bold uppercase tracking-wide text-sky-300/80">
        Jugando
      </dt>
    </div>
  </dl>
</template>
