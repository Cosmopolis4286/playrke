<script setup lang="ts">
/** Visibilidad de la sala: pública (en el lobby) o privada (solo con enlace o código). */
defineProps<{
  modelValue: 'public' | 'private'
  /** En una sala ya existente, pasar a privada cambia su código. */
  changesCode?: boolean
}>()

defineEmits<{ 'update:modelValue': [value: 'public' | 'private'] }>()

const OPTIONS = [
  { value: 'public', title: 'Pública', text: 'Aparece en el lobby y cualquiera puede unirse.' },
  { value: 'private', title: 'Privada con código', text: 'No aparece en el lobby. Entra solo quien tenga el enlace o el código.' }
] as const
</script>

<template>
  <fieldset>
    <legend class="vf-text mb-2 block text-sm font-medium">
      Visibilidad
    </legend>

    <div class="grid gap-3 sm:grid-cols-2">
      <label
        v-for="option in OPTIONS"
        :key="option.value"
        class="vf-option flex cursor-pointer gap-3 rounded-lg p-3"
        :class="modelValue === option.value ? 'vf-option--active' : ''"
      >
        <input
          type="radio"
          name="visibility"
          class="mt-1"
          :value="option.value"
          :checked="modelValue === option.value"
          @change="$emit('update:modelValue', option.value)"
        >
        <span>
          <span class="vf-text block text-sm font-semibold">{{ option.title }}</span>
          <span class="vf-muted block text-xs">{{ option.text }}</span>
        </span>
      </label>
    </div>

    <p v-if="changesCode && modelValue === 'private'" class="vf-muted mt-2 text-xs">
      Al guardar se emitirá un código nuevo de 8 caracteres; el código actual ya pudo verse en el lobby.
    </p>
  </fieldset>
</template>

<style scoped>
.vf-text { color: var(--ds-text); }
.vf-muted { color: var(--ds-text-muted); }
.vf-option { background: var(--ds-surface); border: 1px solid var(--ds-border); }
.vf-option--active { border-color: #6366f1; box-shadow: 0 0 0 1px #6366f1; }
</style>
