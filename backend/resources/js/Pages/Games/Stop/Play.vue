<script setup lang="ts">
import { computed } from 'vue'
import { Head } from '@inertiajs/vue3'
import { useStopGame } from '@js/composables/games/stop/useStopGame'

const props = defineProps<{ gameId: string; userId: string }>()
const g = useStopGame(props.gameId)

const myResult = computed(() => g.reveal.value?.round_totals[props.userId])
const nameOf = computed(() => Object.fromEntries(g.standings.value.map((s) => [s.user_id, s.name])))
const stopperName = computed(() => (g.reveal.value?.stopper_id ? nameOf.value[g.reveal.value.stopper_id] : null))

const STATUS_LABEL: Record<string, string> = {
  valid: 'Válida', invalid: 'Inválida', pending_review: 'En revisión', pending: 'En revisión'
}

function answersFor(categoryId: string) {
  return (g.reveal.value?.answers ?? []).filter((a) => a.category_id === categoryId)
}
</script>

<template>
  <Head title="Stop" />
  <div class="mx-auto flex max-w-2xl flex-col gap-4 p-4">
    <p v-if="g.error.value" role="alert" class="rounded bg-red-100 p-3 text-red-800">
      {{ g.error.value }}
    </p>
    <p v-if="g.loading.value">
      Cargando…
    </p>

    <!-- Sala de espera -->
    <section v-else-if="g.status.value === 'waiting'" class="flex flex-col gap-3">
      <h1 class="text-xl font-bold">
        Sala de espera
      </h1>
      <ul>
        <li v-for="s in g.standings.value" :key="s.user_id">
          {{ s.name }}
        </li>
      </ul>
      <button class="rounded bg-green-600 p-2 text-white" @click="g.start">
        Empezar partida (anfitrión)
      </button>
    </section>

    <!-- Fin -->
    <section v-else-if="g.status.value === 'finished'" class="flex flex-col gap-2">
      <h1 class="text-xl font-bold">
        Resultados finales
      </h1>
      <ol class="flex flex-col gap-1">
        <li v-for="s in g.standings.value" :key="s.user_id" class="flex justify-between rounded border p-2">
          <span>{{ s.position }}. {{ s.name }}</span><strong>{{ s.total_score }} pts</strong>
        </li>
      </ol>
      <a href="/stop" class="text-blue-700 underline">Volver</a>
    </section>

    <!-- Ronda -->
    <section v-else-if="g.round.value" class="flex flex-col gap-3">
      <header class="flex items-center justify-between">
        <h1 class="text-xl font-bold">
          Ronda {{ g.round.value.number }}
        </h1>
        <span class="text-4xl font-black" aria-label="Letra">{{ g.round.value.letter }}</span>
        <span v-if="g.round.value.status !== 'closed'" class="text-lg tabular-nums" aria-live="off">{{ g.countdown.value > 0 ? g.countdown.value : g.remaining.value }}s</span>
      </header>

      <p v-if="g.countdown.value > 0" class="text-center text-2xl">
        ¡Prepárate! Empieza en {{ g.countdown.value }}…
      </p>
      <p v-else-if="g.round.value.status === 'stopped'" class="text-center font-semibold text-orange-700">
        ¡STOP! Terminan de escribir…
      </p>

      <div v-if="g.round.value.status !== 'closed'" class="flex flex-col gap-2">
        <label v-for="c in g.round.value.categories" :key="c.id" class="flex flex-col">
          <span class="font-semibold">{{ c.name }}<small v-if="c.name_es && c.name_es !== c.name" class="ml-1 font-normal text-gray-500">({{ c.name_es }})</small></span>
          <input
            :value="g.answers.value[c.id] ?? ''"
            :disabled="!g.writing.value"
            maxlength="80"
            autocomplete="off"
            class="rounded border p-2 disabled:bg-gray-100"
            @input="g.setAnswer(c.id, ($event.target as HTMLInputElement).value)"
          >
        </label>
        <button
          class="rounded bg-red-600 p-3 text-lg font-bold text-white disabled:opacity-40"
          :disabled="!g.writing.value || !g.allFilled.value || g.round.value.status === 'stopped' || g.stopping.value"
          @click="g.pressStop"
        >
          ¡STOP!
        </button>
      </div>

      <!-- Revisión -->
      <div v-else-if="g.reveal.value" class="flex flex-col gap-3">
        <p v-if="stopperName">
          Pulsó ¡STOP!: <strong>{{ stopperName }}</strong> ({{ g.reveal.value.stop_adjustment > 0 ? '+' : '' }}{{ g.reveal.value.stop_adjustment }})
        </p>
        <p v-if="myResult !== undefined">
          Tu ronda: <strong>{{ myResult }} pts</strong>
        </p>
        <div v-for="c in g.round.value.categories" :key="c.id" class="rounded border p-2">
          <h2 class="font-semibold">
            {{ c.name }}
          </h2>
          <ul>
            <li v-for="a in answersFor(c.id)" :key="a.user_id" class="flex justify-between">
              <span>{{ a.user_name }}: {{ a.text }}<em v-if="a.translation_es && a.translation_es.toLowerCase() !== a.text.toLowerCase()"> = {{ a.translation_es }}</em> <small>({{ STATUS_LABEL[a.status] }})</small>
                <span
                  v-if="a.word_id && a.user_id !== userId"
                  class="ml-2 inline-flex gap-1"
                  role="group"
                  aria-label="¿Es una palabra válida?"
                >
                  <button
                    type="button"
                    :class="['rounded border px-2 text-sm', g.myVotes.value[a.word_id] === 'approve' && 'bg-green-100']"
                    :aria-pressed="g.myVotes.value[a.word_id] === 'approve'"
                    @click="g.vote(a.word_id, 'approve')"
                  >👍 Válida</button>
                  <button
                    type="button"
                    :class="['rounded border px-2 text-sm', g.myVotes.value[a.word_id] === 'reject' && 'bg-red-100']"
                    :aria-pressed="g.myVotes.value[a.word_id] === 'reject'"
                    @click="g.vote(a.word_id, 'reject')"
                  >👎 No</button>
                </span></span><strong>{{ a.points }}</strong>
            </li>
          </ul>
        </div>
        <ol class="flex flex-col gap-1">
          <li v-for="s in g.standings.value" :key="s.user_id" class="flex justify-between">
            <span>{{ s.name }}</span><strong>{{ s.total_score }}</strong>
          </li>
        </ol>
        <p class="text-sm text-gray-600">
          La siguiente ronda empieza sola.
        </p>
      </div>
    </section>
  </div>
</template>
