<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { getRoute } from '@js/routes/triviaRoutes'
import { showToast } from '@js/utils/toast'
import Breadcrumb from '@js/Components/Common/Breadcrumb/Breadcrumb.vue'
import { crumbs } from '@js/Components/Common/Breadcrumb/breadcrumbs'

interface ReportItem {
  id: string
  text: string
  options: string[]
  correct_option_index: number
  explanation: string | null
  difficulty: 'easy' | 'medium' | 'hard'
  is_active: boolean
  /** Jugadores que la reportaron. */
  total: number
  reasons: Record<string, number>
  notes: { note: string, at: string }[]
  last_at: string
}

defineProps<{
  items: ReportItem[]
  status: 'open' | 'resolved'
  counts: { open: number, resolved: number }
}>()

const BANK = 'all'

const REASONS: Record<string, string> = {
  wrong_answer: 'Respuesta incorrecta',
  unclear: 'Confusa',
  outdated: 'Desactualizada',
  offensive: 'Ofensiva',
  other: 'Otro'
}

const DIFFICULTY: Record<string, string> = { easy: 'Fácil', medium: 'Media', hard: 'Difícil' }

function setStatus(status: 'open' | 'resolved'): void {
  router.get(getRoute('questionReports'), { status }, { preserveState: true, replace: true })
}

function resolve(item: ReportItem): void {
  router.post(getRoute('questionReportResolve', { questionId: item.id }), {}, {
    preserveScroll: true,
    onSuccess: () => showToast('Reportes marcados como revisados.', 'success'),
    onError: () => showToast('No se pudo actualizar.', 'error')
  })
}

function toggleActive(item: ReportItem): void {
  router.patch(getRoute('questionsToggleActive', { roomId: BANK, questionId: item.id }), {}, {
    preserveScroll: true,
    onSuccess: () => showToast(item.is_active ? 'Pregunta desactivada.' : 'Pregunta activada.', 'success'),
    onError: () => showToast('No se pudo actualizar la pregunta.', 'error')
  })
}

const date = (value: string) => new Date(value.replace(' ', 'T')).toLocaleDateString('es', { day: '2-digit', month: 'short' })
</script>

<template>
  <Head title="Reportes de preguntas · Trivia" />

  <div class="mx-auto max-w-4xl px-4 py-6">
    <Breadcrumb class="mb-2" :items="crumbs('Trivia', { label: 'Banco de preguntas', route: getRoute('questionsIndex', { roomId: BANK }) }, 'Reportes')" />

    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
      <div>
        <h1 class="text-2xl font-bold">
          ⚑ Reportes de preguntas
        </h1>
        <p class="mt-1 text-sm opacity-70">
          Lo que los jugadores marcaron como incorrecto, confuso, viejo u ofensivo. No se muestra quién reportó, y un reporte
          nunca desactiva la pregunta por sí solo.
        </p>
      </div>
      <div class="inline-flex overflow-hidden rounded-md border border-gray-300 text-sm dark:border-gray-600" role="group" aria-label="Estado de los reportes">
        <button
          type="button"
          class="px-3 py-1.5"
          :class="status === 'open' ? 'bg-blue-600 text-white' : 'hover:bg-gray-100 dark:hover:bg-gray-700'"
          :aria-pressed="status === 'open'"
          @click="setStatus('open')"
        >
          Por revisar ({{ counts.open }})
        </button>
        <button
          type="button"
          class="px-3 py-1.5"
          :class="status === 'resolved' ? 'bg-blue-600 text-white' : 'hover:bg-gray-100 dark:hover:bg-gray-700'"
          :aria-pressed="status === 'resolved'"
          @click="setStatus('resolved')"
        >
          Revisados ({{ counts.resolved }})
        </button>
      </div>
    </div>

    <p v-if="items.length === 0" class="rounded-lg border border-dashed border-gray-300 p-8 text-center opacity-70 dark:border-gray-600">
      {{ status === 'open' ? 'No hay reportes por revisar. 🎉' : 'Todavía no hay reportes revisados.' }}
    </p>

    <ul v-else class="space-y-4">
      <li v-for="item in items" :key="item.id" class="rounded-lg border border-gray-200 p-4 shadow-sm dark:border-gray-700">
        <div class="flex flex-wrap items-start justify-between gap-2">
          <p class="min-w-0 flex-1 font-semibold">
            {{ item.text }}
          </p>
          <span class="rounded-full bg-amber-500/20 px-2 py-0.5 text-xs font-bold text-amber-600">
            {{ item.total }} {{ item.total === 1 ? 'jugador' : 'jugadores' }}
          </span>
        </div>

        <ul class="mt-2 grid gap-1 text-sm sm:grid-cols-2">
          <li
            v-for="(option, index) in item.options"
            :key="index"
            class="rounded px-2 py-1"
            :class="index === item.correct_option_index ? 'bg-green-500/15 font-semibold text-green-700 dark:text-green-400' : 'opacity-80'"
          >
            <span class="font-mono">{{ String.fromCharCode(65 + index) }}.</span> {{ option }}
            <span v-if="index === item.correct_option_index" class="sr-only"> (respuesta marcada como correcta)</span>
            <span v-if="index === item.correct_option_index" aria-hidden="true"> ✓</span>
          </li>
        </ul>
        <p v-if="item.explanation" class="mt-2 text-xs opacity-70">
          <strong>Explicación:</strong> {{ item.explanation }}
        </p>

        <div class="mt-3 flex flex-wrap items-center gap-2 text-xs">
          <span v-for="(count, reason) in item.reasons" :key="reason" class="rounded-full bg-gray-200 px-2 py-0.5 dark:bg-gray-700">
            {{ REASONS[reason] ?? reason }} · {{ count }}
          </span>
          <span class="opacity-60">{{ DIFFICULTY[item.difficulty] }} · último reporte {{ date(item.last_at) }}</span>
          <span v-if="!item.is_active" class="rounded-full bg-red-500/20 px-2 py-0.5 font-semibold text-red-600">Desactivada</span>
        </div>

        <ul v-if="item.notes.length" class="mt-3 space-y-1 border-l-2 border-gray-300 pl-3 text-sm dark:border-gray-600" aria-label="Notas de los jugadores">
          <li v-for="(note, index) in item.notes" :key="index" class="opacity-90">
            “{{ note.note }}” <span class="text-xs opacity-50">{{ date(note.at) }}</span>
          </li>
        </ul>

        <div class="mt-4 flex flex-wrap gap-2">
          <Link
            :href="getRoute('questionsEdit', { roomId: BANK, questionId: item.id })"
            class="rounded-md bg-blue-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-blue-700"
          >
            Editar pregunta
          </Link>
          <button type="button" class="rounded-md border border-gray-300 px-3 py-1.5 text-sm hover:bg-gray-100 dark:border-gray-600 dark:hover:bg-gray-700" @click="toggleActive(item)">
            {{ item.is_active ? 'Desactivar' : 'Activar' }}
          </button>
          <button
            v-if="status === 'open'"
            type="button"
            class="rounded-md border border-gray-300 px-3 py-1.5 text-sm hover:bg-gray-100 dark:border-gray-600 dark:hover:bg-gray-700"
            @click="resolve(item)"
          >
            Descartar reportes
          </button>
        </div>
      </li>
    </ul>
  </div>
</template>
