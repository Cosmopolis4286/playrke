<script setup lang="ts">
import { computed } from 'vue'
import { Head } from '@inertiajs/vue3'
import { useStopGame } from '@js/composables/games/stop/useStopGame'
import StopPage from '@js/Components/games/Stop/StopPage.vue'
import StopPanel from '@js/Components/games/Stop/StopPanel.vue'
import StopTimer from '@js/Components/games/Stop/StopTimer.vue'

const props = defineProps<{ gameId: string; userId: string }>()
const g = useStopGame(props.gameId)

const myResult = computed(() => g.reveal.value?.round_totals[props.userId])
const nameOf = computed(() => Object.fromEntries(g.standings.value.map((s) => [s.user_id, s.name])))
const stopperName = computed(() => (g.reveal.value?.stopper_id ? nameOf.value[g.reveal.value.stopper_id] : null))
const roundTotal = computed(() => (g.round.value ? Math.max(1, Math.round((g.round.value.ends_at_ms - g.round.value.started_at_ms) / 1000)) : 1))
const medals = ['🥇', '🥈', '🥉']

const STATUS_LABEL: Record<string, string> = {
  valid: 'Válida', invalid: 'Inválida', pending_review: 'En revisión', pending: 'En revisión'
}
const STATUS_TONE: Record<string, string> = {
  valid: 'text-green-300', invalid: 'text-red-300', pending_review: 'text-amber-300', pending: 'text-amber-300'
}

function answersFor(categoryId: string) {
  return (g.reveal.value?.answers ?? []).filter((a) => a.category_id === categoryId)
}
function medal(position: number | null): string {
  return position !== null && position >= 1 && position <= 3 ? medals[position - 1] : `${position ?? '·'}.`
}
</script>

<template>
  <Head title="Stop" />
  <StopPage width="medium">
    <p v-if="g.error.value" role="alert" class="rounded-lg border-2 border-red-400 bg-red-500/20 p-3 text-red-100">
      {{ g.error.value }}
    </p>
    <p v-if="g.loading.value" class="text-center text-lg">
      Cargando…
    </p>

    <!-- Sala de espera -->
    <StopPanel v-else-if="g.status.value === 'waiting'">
      <h1 class="mb-1 text-xl font-bold">
        {{ g.room.value?.title ?? 'Sala de espera' }}
      </h1>
      <p v-if="g.room.value?.code" class="mb-3 text-amber-100">
        Código para invitar: <strong class="select-all text-2xl tracking-widest text-amber-300">{{ g.room.value.code }}</strong>
      </p>
      <ul class="mb-3 flex flex-wrap gap-2">
        <li v-for="s in g.standings.value" :key="s.user_id" class="rounded-full bg-white/10 px-3 py-1">
          {{ s.name }}
        </li>
      </ul>
      <p class="mb-3 text-sm text-amber-100/80">
        Se necesitan al menos 2 jugadores para empezar.
      </p>
      <button v-if="g.room.value?.is_host" class="w-full rounded-xl bg-green-500 p-3 text-lg font-black text-[#0b2a14]" @click="g.start">
        Empezar partida
      </button>
      <p v-else class="text-center text-amber-100/80" role="status">
        Esperando a que el anfitrión empiece la partida…
      </p>
    </StopPanel>

    <!-- Fin -->
    <StopPanel v-else-if="g.status.value === 'finished'" tone="warning">
      <h1 class="mb-3 text-center text-2xl font-black">
        Resultados finales
      </h1>
      <ol class="flex flex-col gap-2">
        <li
          v-for="s in g.standings.value"
          :key="s.user_id"
          class="flex justify-between rounded-xl bg-white/10 p-3 text-lg"
          :class="s.user_id === userId && 'ring-2 ring-amber-300'"
        >
          <span>{{ medal(s.position) }} {{ s.name }}</span><strong>{{ s.total_score }} pts</strong>
        </li>
      </ol>
      <a href="/stop" class="mt-4 block rounded-xl bg-amber-400 p-3 text-center text-lg font-black text-[#1f1030]">Jugar de nuevo</a>
    </StopPanel>

    <!-- Ronda -->
    <template v-else-if="g.round.value">
      <StopPanel>
        <div class="flex items-center justify-between gap-3">
          <div>
            <p class="text-sm uppercase tracking-wider text-amber-100/70">
              Ronda {{ g.round.value.number }}
            </p>
            <h1 class="text-base font-bold">
              Letra
            </h1>
          </div>
          <span class="flex h-20 w-20 items-center justify-center rounded-2xl bg-amber-400 text-5xl font-black text-[#1f1030]" aria-label="Letra de la ronda">{{ g.round.value.letter }}</span>
        </div>
        <StopTimer
          v-if="g.round.value.status !== 'closed' && g.countdown.value === 0"
          class="mt-3"
          :seconds="g.remaining.value"
          :total="roundTotal"
        />
        <p v-if="g.countdown.value > 0" class="mt-3 text-center text-3xl font-black" role="status">
          ¡Prepárate! {{ g.countdown.value }}…
        </p>
        <p v-else-if="g.round.value.status === 'stopped'" class="mt-3 text-center text-lg font-bold text-red-300" role="status">
          ¡STOP! Terminad de escribir…
        </p>
      </StopPanel>

      <StopPanel v-if="g.round.value.status !== 'closed'">
        <div class="flex flex-col gap-3">
          <label v-for="c in g.round.value.categories" :key="c.id" class="flex flex-col gap-1">
            <span class="font-bold">{{ c.name }}<small v-if="c.name_es && c.name_es !== c.name" class="ml-1 font-normal text-amber-100/70">({{ c.name_es }})</small></span>
            <input
              :value="g.answers.value[c.id] ?? ''"
              :disabled="!g.writing.value"
              maxlength="80"
              autocomplete="off"
              autocapitalize="off"
              spellcheck="false"
              class="w-full rounded-lg border-2 bg-white p-3 text-lg disabled:bg-white/40"
              @input="g.setAnswer(c.id, ($event.target as HTMLInputElement).value)"
            >
          </label>
          <button
            class="rounded-xl bg-red-600 p-4 text-2xl font-black tracking-widest text-white disabled:opacity-40"
            :disabled="!g.writing.value || !g.allFilled.value || g.round.value.status === 'stopped' || g.stopping.value"
            @click="g.pressStop"
          >
            ¡STOP!
          </button>
          <p v-if="g.writing.value && !g.allFilled.value" class="text-center text-sm text-amber-100/70">
            Llena todas las categorías para poder pulsar STOP.
          </p>
        </div>
      </StopPanel>

      <!-- Revisión -->
      <template v-else-if="g.reveal.value">
        <StopPanel tone="warning">
          <p v-if="stopperName">
            Pulsó ¡STOP!: <strong>{{ stopperName }}</strong> ({{ g.reveal.value.stop_adjustment > 0 ? '+' : '' }}{{ g.reveal.value.stop_adjustment }})
          </p>
          <p v-if="myResult !== undefined" class="text-xl">
            Tu ronda: <strong>{{ myResult }} pts</strong>
          </p>
        </StopPanel>
        <StopPanel v-for="c in g.round.value.categories" :key="c.id">
          <h2 class="mb-2 font-bold">
            {{ c.name }}
          </h2>
          <ul class="flex flex-col gap-2">
            <li v-for="a in answersFor(c.id)" :key="a.user_id" class="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-white/5 p-2">
              <span>
                <strong>{{ a.user_name }}:</strong> {{ a.text }}<em v-if="a.translation_es && a.translation_es.toLowerCase() !== a.text.toLowerCase()" class="text-amber-100/80"> = {{ a.translation_es }}</em>
                <small class="ml-1" :class="STATUS_TONE[a.status]">{{ STATUS_LABEL[a.status] }}</small>
              </span>
              <span class="flex items-center gap-2">
                <span
                  v-if="a.word_id && a.user_id !== userId"
                  class="inline-flex gap-1"
                  role="group"
                  aria-label="¿Es una palabra válida?"
                >
                  <button
                    type="button"
                    :class="['rounded-lg border-2 px-2 py-1 text-sm', g.myVotes.value[a.word_id] === 'approve' && 'bg-green-500/30']"
                    :aria-pressed="g.myVotes.value[a.word_id] === 'approve'"
                    @click="g.vote(a.word_id, 'approve')"
                  >👍 Válida</button>
                  <button
                    type="button"
                    :class="['rounded-lg border-2 px-2 py-1 text-sm', g.myVotes.value[a.word_id] === 'reject' && 'bg-red-500/30']"
                    :aria-pressed="g.myVotes.value[a.word_id] === 'reject'"
                    @click="g.vote(a.word_id, 'reject')"
                  >👎 No</button>
                </span>
                <strong class="w-12 text-right text-lg">{{ a.points }}</strong>
              </span>
            </li>
          </ul>
        </StopPanel>
        <StopPanel>
          <h2 class="mb-2 font-bold">
            Marcador
          </h2>
          <ol class="flex flex-col gap-1">
            <li
              v-for="s in g.standings.value"
              :key="s.user_id"
              class="flex justify-between"
              :class="s.user_id === userId && 'font-black text-amber-300'"
            >
              <span>{{ s.name }}</span><strong>{{ s.total_score }}</strong>
            </li>
          </ol>
          <p class="mt-2 text-sm text-amber-100/70">
            La siguiente ronda empieza sola.
          </p>
        </StopPanel>
      </template>
    </template>
  </StopPage>
</template>
