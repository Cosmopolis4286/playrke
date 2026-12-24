<script setup lang="ts">
import { ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import { stopApi } from '@js/composables/games/stop/stopApi'

interface PendingWord { id: string; word: string; locale: string; letter: string; category: string; approvals: number; rejections: number }

const props = defineProps<{ words: PendingWord[] }>()
const list = ref<PendingWord[]>([...props.words])
const error = ref<string | null>(null)

async function decide(id: string, status: 'approved' | 'rejected'): Promise<void> {
  error.value = null
  const res = await stopApi.moderate(id, status)
  if (res.ok) list.value = list.value.filter((w) => w.id !== id)
  else error.value = res.data.message ?? 'No se pudo guardar la decisión.'
}
</script>

<template>
  <Head title="Stop · Moderación" />
  <div class="mx-auto flex max-w-3xl flex-col gap-4 p-4">
    <h1 class="text-2xl font-bold">
      Stop · Palabras por revisar
    </h1>
    <p v-if="error" role="alert" class="rounded bg-red-100 p-3 text-red-800">
      {{ error }}
    </p>
    <p v-if="list.length === 0" class="text-gray-600">
      No hay palabras pendientes.
    </p>
    <ul class="flex flex-col gap-2">
      <li v-for="w in list" :key="w.id" class="flex flex-wrap items-center justify-between gap-2 rounded border p-3">
        <div>
          <strong>{{ w.word }}</strong>
          <span class="ml-2 text-sm text-gray-600">{{ w.category }} · {{ w.locale.toUpperCase() }} · letra {{ w.letter }}</span>
          <div class="text-sm">
            👍 {{ w.approvals }} · 👎 {{ w.rejections }}
          </div>
        </div>
        <div class="flex gap-2">
          <button class="rounded bg-green-600 px-3 py-1 text-white" @click="decide(w.id, 'approved')">
            Aprobar
          </button>
          <button class="rounded bg-red-600 px-3 py-1 text-white" @click="decide(w.id, 'rejected')">
            Rechazar
          </button>
        </div>
      </li>
    </ul>
  </div>
</template>
