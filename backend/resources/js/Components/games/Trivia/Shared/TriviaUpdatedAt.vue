<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'

/**
 * «Actualizado hace X»: el ranking y las estadísticas globales se comparten en caché hasta un minuto; esto deja claro
 * que no son datos en vivo. Se refresca solo cada 30 s.
 */
const props = defineProps<{ at?: string | null }>()

const now = ref(Date.now())
let timer: ReturnType<typeof setInterval> | null = null

onMounted(() => { timer = setInterval(() => { now.value = Date.now() }, 30_000) })
onUnmounted(() => { if (timer) clearInterval(timer) })

const label = computed(() => {
  if (!props.at) return null
  const at = Date.parse(props.at)
  if (Number.isNaN(at)) return null
  const minutes = Math.floor(Math.max(0, now.value - at) / 60_000)
  if (minutes < 1) return 'Actualizado hace unos segundos'
  if (minutes < 60) return `Actualizado hace ${minutes} min`
  return `Actualizado hace ${Math.floor(minutes / 60)} h`
})
</script>

<template>
  <p v-if="label" class="text-xs opacity-60" data-testid="trivia-updated-at">
    {{ label }}
  </p>
</template>
