<script setup lang="ts">
import type { TriviaDifficultyMetrics } from '@js/types/games/trivia/metrics'

defineProps<{ data: TriviaDifficultyMetrics | null; error: string | null }>()
const LABEL: Record<string, string> = { easy: 'fácil', medium: 'media', hard: 'difícil' }
const label = (d: string): string => LABEL[d] ?? d
</script>

<template>
  <div class="card mb-3">
    <div class="card-header">
      <h5 class="card-title mb-0">
        Dificultad declarada vs. real
      </h5>
    </div>
    <div class="card-body">
      <div v-if="error" class="alert alert-warning mb-0">
        {{ error }}
      </div>
      <template v-else-if="data">
        <p class="small">
          Real: fácil ≥ {{ data.thresholds.easy_from_pct }}% de acierto, difícil &lt; {{ data.thresholds.hard_below_pct }}%.
          <strong>{{ data.mismatch_count }}</strong> preguntas no coinciden con lo declarado (mínimo {{ data.min_sample }} respuestas).
        </p>
        <table class="table table-sm">
          <thead>
            <tr>
              <th>Categoría</th><th>Declarada</th><th class="text-end">
                Preguntas
              </th><th class="text-end">
                Respuestas
              </th><th class="text-end">
                Acierto
              </th><th class="text-end">
                ms
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="m in data.matrix" :key="m.category + m.declared">
              <td>{{ m.category }}</td>
              <td>{{ label(m.declared) }}</td>
              <td class="text-end">
                {{ m.questions }}
              </td>
              <td class="text-end">
                {{ m.answers }}
              </td>
              <td class="text-end">
                {{ m.correct_pct }}%
              </td>
              <td class="text-end">
                {{ m.avg_ms }}
              </td>
            </tr>
          </tbody>
        </table>
        <ul class="small mb-0">
          <li v-for="q in data.mismatches" :key="q.question_id">
            {{ q.text }} — declarada <strong>{{ label(q.declared) }}</strong>, real <strong>{{ label(q.real) }}</strong> ({{ q.correct_pct }}% en {{ q.answers }} respuestas)
          </li>
        </ul>
      </template>
    </div>
  </div>
</template>
