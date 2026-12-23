<script setup lang="ts">
/**
 * Modalidad de juego de la sala: Clásica o Battle (duelo con energía y habilidades).
 * Battle es siempre gratuita: sin cuota, premio ni patrocinio.
 */
defineProps<{
  modelValue: 'classic' | 'battle'
  /** Battle está activado en este entorno (TRIVIA_BATTLE_ENABLED). */
  battleAvailable: boolean
  error?: string
}>()

defineEmits<{ 'update:modelValue': [value: 'classic' | 'battle'] }>()

const OPTIONS = [
  { value: 'classic', title: 'Clásica', text: 'Trivia tradicional, con o sin premio.' },
  { value: 'battle', title: 'Battle', text: 'Energía y habilidades para frenar a tus rivales. Siempre gratuita, sin premios.' }
] as const
</script>

<template>
  <fieldset>
    <legend class="rs-text mb-2 block text-sm font-medium">
      Modalidad
    </legend>

    <div class="grid gap-3 sm:grid-cols-2">
      <label
        v-for="option in OPTIONS"
        :key="option.value"
        class="rs-option flex gap-3 rounded-lg p-3"
        :class="[
          modelValue === option.value ? 'rs-option--active' : '',
          option.value === 'battle' && !battleAvailable ? 'cursor-not-allowed opacity-50' : 'cursor-pointer'
        ]"
      >
        <input
          type="radio"
          name="ruleset"
          class="mt-1"
          :value="option.value"
          :checked="modelValue === option.value"
          :disabled="option.value === 'battle' && !battleAvailable"
          @change="$emit('update:modelValue', option.value)"
        >
        <span>
          <span class="rs-text block text-sm font-semibold">{{ option.title }}</span>
          <span class="rs-muted block text-xs">{{ option.text }}</span>
        </span>
      </label>
    </div>

    <p v-if="!battleAvailable" class="rs-muted mt-2 text-xs">
      Battle no está activado en este entorno.
    </p>
    <p v-else-if="modelValue === 'battle'" class="rs-muted mt-2 text-xs">
      La entrada, el premio y el patrocinio no aplican y se guardarán en cero.
    </p>
    <p v-if="error" class="mt-2 text-sm text-red-600">
      {{ error }}
    </p>
  </fieldset>
</template>

<style scoped>
.rs-text { color: var(--ds-text); }
.rs-muted { color: var(--ds-text-muted); }
.rs-option { background: var(--ds-surface); border: 1px solid var(--ds-border); }
.rs-option--active { border-color: #6366f1; box-shadow: 0 0 0 1px #6366f1; }
</style>
