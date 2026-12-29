<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { Head } from '@inertiajs/vue3'
import { usePvpQueue, pvpPreview } from '@js/composables/games/trivia/usePvpQueue'
import type { PvpProps } from '@js/types/games/trivia/pvp'
import Breadcrumb from '@js/Components/Common/Breadcrumb/Breadcrumb.vue'
import { crumbs } from '@js/Components/Common/Breadcrumb/breadcrumbs'
import TriviaArcadePage from '@js/Components/games/Trivia/Arcade/TriviaArcadePage.vue'
import TriviaPanel from '@js/Components/games/Trivia/Arcade/TriviaPanel.vue'
import TriviaStateCard from '@js/Components/games/Trivia/Play/TriviaStateCard.vue'

const props = defineProps<{ pvp: PvpProps }>()

const queue = usePvpQueue(props.pvp.status)
const { status, busy, error, searching } = queue

const currencyId = ref(props.pvp.currencies[0]?.currency_id ?? '')
const currency = computed(() => props.pvp.currencies.find(c => c.currency_id === currencyId.value) ?? props.pvp.currencies[0])
const entry = ref(currency.value?.entries[0] ?? 0)
const size = ref(props.pvp.sizes[0] ?? 2)

// Al cambiar de moneda la entrada elegida puede no existir en la nueva.
watch(currency, (c) => { if (c && !c.entries.includes(entry.value)) entry.value = c.entries[0] })

const preview = computed(() => pvpPreview(entry.value, size.value, props.pvp.rake_percent, props.pvp.payouts[String(size.value)]))
const money = (value: number) => `${currency.value?.symbol ?? ''}${value.toFixed(2)}`
const finished = computed(() => status.value && !searching.value && status.value.status !== 'matched')

async function search(): Promise<void> {
  await queue.search(currencyId.value, entry.value, size.value)
}
</script>

<template>
  <Head title="Partida rápida PvP · Trivia" />

  <TriviaArcadePage>
    <Breadcrumb :items="crumbs('Trivia', 'Partida rápida PvP')" />

    <TriviaStateCard
      v-if="!pvp.enabled || pvp.currencies.length === 0"
      icon="⚔️"
      title="PvP no disponible"
      text="Las partidas rápidas PvP no están activas por ahora."
    />

    <!-- Buscando rivales -->
    <TriviaPanel v-else-if="searching && status">
      <div class="space-y-3 text-center" role="status" aria-live="polite">
        <p class="text-4xl" aria-hidden="true">
          🔎
        </p>
        <h1 class="text-2xl font-black">
          Buscando {{ status.size - 1 }} {{ status.size - 1 === 1 ? 'rival' : 'rivales' }}…
        </h1>
        <p class="text-sm text-slate-300">
          Llevas {{ status.waited_seconds }} s · la búsqueda termina en {{ status.seconds_left }} s si no hay mesa.
        </p>
        <p class="text-xs text-slate-400">
          No se cobra nada hasta que la mesa esté completa.
        </p>
        <button
          type="button"
          class="rounded-xl border-2 border-red-400/50 px-4 py-2 font-bold text-red-300 hover:bg-red-400/10 focus:outline-none focus-visible:ring-2 focus-visible:ring-red-300"
          @click="queue.cancel()"
        >
          Cancelar búsqueda
        </button>
      </div>
    </TriviaPanel>

    <TriviaPanel v-else>
      <div class="space-y-4">
        <div class="space-y-1 text-center">
          <p class="text-4xl" aria-hidden="true">
            ⚔️
          </p>
          <h1 class="text-2xl font-black">
            Partida rápida PvP
          </h1>
          <p class="text-sm text-slate-300">
            Elige cuánto entras y contra cuántos rivales juegas. El pozo es la suma de las entradas, menos {{ pvp.rake_percent }} % de comisión.
          </p>
        </div>

        <p v-if="finished && status?.status === 'expired'" class="text-center text-sm text-amber-300" role="status">
          No se completó una mesa a tiempo. No se te cobró nada.
        </p>
        <p v-else-if="finished && status?.status === 'failed'" class="text-center text-sm text-red-400" role="alert">
          {{ status.message ?? 'La mesa no pudo armarse.' }}
        </p>

        <div
          v-if="pvp.currencies.length > 1"
          class="flex flex-wrap justify-center gap-2"
          role="group"
          aria-label="Moneda"
        >
          <button
            v-for="c in pvp.currencies"
            :key="c.currency_id"
            type="button"
            :aria-pressed="c.currency_id === currencyId"
            class="rounded-lg border-2 px-3 py-1 font-bold focus:outline-none focus-visible:ring-2 focus-visible:ring-cyan-300"
            :class="c.currency_id === currencyId ? 'border-cyan-300 bg-cyan-300/20' : 'border-sky-500/40'"
            @click="currencyId = c.currency_id"
          >
            {{ c.iso }}
          </button>
        </div>

        <div>
          <p class="mb-1 text-sm font-bold text-slate-200">
            Entrada
          </p>
          <div class="flex flex-wrap gap-2" role="group" aria-label="Entrada">
            <button
              v-for="amount in currency?.entries ?? []"
              :key="amount"
              type="button"
              :aria-pressed="amount === entry"
              class="rounded-lg border-2 px-4 py-2 font-black focus:outline-none focus-visible:ring-2 focus-visible:ring-cyan-300"
              :class="amount === entry ? 'border-cyan-300 bg-cyan-300/20' : 'border-sky-500/40'"
              @click="entry = amount"
            >
              {{ money(amount) }}
            </button>
          </div>
        </div>

        <div>
          <p class="mb-1 text-sm font-bold text-slate-200">
            Jugadores en la mesa
          </p>
          <div class="flex flex-wrap gap-2" role="group" aria-label="Jugadores en la mesa">
            <button
              v-for="n in pvp.sizes"
              :key="n"
              type="button"
              :aria-pressed="n === size"
              class="rounded-lg border-2 px-4 py-2 font-black focus:outline-none focus-visible:ring-2 focus-visible:ring-cyan-300"
              :class="n === size ? 'border-cyan-300 bg-cyan-300/20' : 'border-sky-500/40'"
              @click="size = n"
            >
              {{ n }}
            </button>
          </div>
        </div>

        <div class="rounded-xl border-2 border-emerald-400/40 bg-emerald-400/10 p-3 text-center" aria-live="polite">
          <p class="text-xs text-slate-300">
            Pozo {{ money(preview.pot) }} − comisión {{ money(preview.rake) }} = {{ money(preview.net) }} para repartir
          </p>
          <p v-for="prize in preview.prizes" :key="prize.rank" class="text-xl font-black text-emerald-200">
            {{ prize.rank === 1 ? '🏆 Ganador' : `Puesto ${prize.rank}` }}: {{ money(prize.amount) }}
          </p>
        </div>

        <p v-if="error" class="text-center text-sm text-red-400" role="alert">
          {{ error }}
        </p>

        <button
          type="button"
          :disabled="busy"
          class="w-full rounded-xl bg-emerald-500 px-4 py-3 text-lg font-black text-slate-900 transition hover:bg-emerald-400 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-200 disabled:opacity-50"
          @click="search"
        >
          Buscar partida · entrada {{ money(entry) }}
        </button>
        <p class="text-center text-xs text-slate-400">
          Solo se cobra cuando la mesa se completa. Si no se completa, no pagas nada. Juega con responsabilidad: se aplican tus límites.
        </p>
      </div>
    </TriviaPanel>
  </TriviaArcadePage>
</template>
