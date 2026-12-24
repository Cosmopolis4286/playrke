<script setup lang="ts">
import { computed, ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import { stopApi } from '@js/composables/games/stop/stopApi'
import { stopText } from '@js/composables/games/stop/stopText'
import StopPage from '@js/Components/games/Stop/StopPage.vue'
import StopPanel from '@js/Components/games/Stop/StopPanel.vue'
import type { StopMetricsPayload } from '@js/types/stop'

const props = defineProps<{ uiLocale: string; windows: number[]; days: number; metrics: StopMetricsPayload }>()
const t = stopText(props.uiLocale)

const days = ref(props.days)
const data = ref<StopMetricsPayload>(props.metrics)
const loading = ref(false)
const error = ref<string | null>(null)

const report = computed(() => data.value.report)
const health = computed(() => data.value.health)
const alerts = computed(() => [...health.value.alerts, ...report.value.alerts])
const hasGames = computed(() => report.value.games > 0)
const updated = computed(() => new Date(data.value.generated_at).toLocaleTimeString(props.uiLocale))

const pct = (n: number | null | undefined): string => (n === null || n === undefined ? '—' : `${Math.round(n * 1000) / 10} %`)
const num = (n: number | null | undefined): string => (n === null || n === undefined ? '—' : String(n))
const secs = (n: number | null | undefined): string => (n === null || n === undefined ? '—' : t('metrics.seconds', { n }))
const windowLabel = (d: number): string => (d === 0 ? t('metrics.all') : t('metrics.days', { n: d }))
const entries = (o: Record<string, number>): Array<[string, number]> => Object.entries(o)

async function load(next: number = days.value): Promise<void> {
  loading.value = true
  error.value = null
  const res = await stopApi.metrics(next)
  loading.value = false
  if (res.ok) {
    data.value = res.data
    days.value = next
  } else {
    error.value = res.data.message ?? t('metrics.loadFailed')
  }
}
</script>

<template>
  <Head :title="`Stop · ${t('metrics.title')}`" />
  <StopPage width="medium" :home-label="t('home')">
    <template #aside>
      <a href="/stop/admin/words" class="text-sm font-bold text-amber-200 underline">{{ t('metrics.words') }}</a>
    </template>

    <div class="flex flex-wrap items-center justify-between gap-3">
      <h1 class="text-2xl font-bold">
        {{ t('metrics.title') }}
      </h1>
      <div class="flex flex-wrap items-center gap-2">
        <label class="text-sm text-amber-100/80" for="stop-metrics-window">{{ t('metrics.window') }}</label>
        <select
          id="stop-metrics-window"
          :value="days"
          class="rounded-lg p-2"
          :disabled="loading"
          @change="load(Number(($event.target as HTMLSelectElement).value))"
        >
          <option v-for="w in windows" :key="w" :value="w">
            {{ windowLabel(w) }}
          </option>
        </select>
        <button class="rounded-lg bg-amber-400 px-3 py-2 font-bold text-[#1f1030] disabled:opacity-50" :disabled="loading" @click="load()">
          {{ t('metrics.refresh') }}
        </button>
      </div>
    </div>
    <p class="text-xs text-amber-100/60">
      {{ t('metrics.updated', { time: updated }) }}
    </p>
    <p v-if="error" role="alert" class="rounded-lg border-2 border-red-400 bg-red-500/20 p-3 text-red-100">
      {{ error }}
    </p>

    <!-- Alertas -->
    <StopPanel :tone="alerts.length ? 'warning' : undefined">
      <h2 class="mb-2 font-bold">
        {{ t('metrics.alerts') }}
      </h2>
      <ul v-if="alerts.length" class="flex list-disc flex-col gap-1 pl-5">
        <li v-for="a in alerts" :key="a">
          {{ a }}
        </li>
      </ul>
      <p v-else class="text-amber-100/80">
        {{ t('metrics.noAlerts') }}
      </p>
      <p v-if="report.games < 20" class="mt-2 text-xs text-amber-100/60">
        {{ t('metrics.alertsNeedData') }}
      </p>
    </StopPanel>

    <!-- En vivo -->
    <StopPanel>
      <h2 class="mb-2 font-bold">
        {{ t('metrics.live') }}
      </h2>
      <dl class="grid grid-cols-2 gap-3 sm:grid-cols-3">
        <div>
          <dt class="text-xs text-amber-100/70">
            {{ t('metrics.playingGames') }}
          </dt><dd class="text-xl font-black">
            {{ health.live.playing_games }}
          </dd>
        </div>
        <div>
          <dt class="text-xs text-amber-100/70">
            {{ t('metrics.playersInPlay') }}
          </dt><dd class="text-xl font-black">
            {{ health.live.players_in_play }}
          </dd>
        </div>
        <div>
          <dt class="text-xs text-amber-100/70">
            {{ t('metrics.waitingRooms') }}
          </dt><dd class="text-xl font-black">
            {{ health.live.waiting_rooms }}
          </dd>
        </div>
        <div>
          <dt class="text-xs text-amber-100/70">
            {{ t('metrics.roundsNotClosed') }}
          </dt><dd class="text-xl font-black" :class="health.stuck.rounds_not_closed && 'text-red-300'">
            {{ health.stuck.rounds_not_closed }}
          </dd>
        </div>
        <div>
          <dt class="text-xs text-amber-100/70">
            {{ t('metrics.gamesNotAdvancing') }}
          </dt><dd class="text-xl font-black" :class="health.stuck.games_not_advancing && 'text-red-300'">
            {{ health.stuck.games_not_advancing }}
          </dd>
        </div>
        <div>
          <dt class="text-xs text-amber-100/70">
            {{ t('metrics.waitingNotCancelled') }}
          </dt><dd class="text-xl font-black" :class="health.stuck.waiting_rooms_not_cancelled && 'text-red-300'">
            {{ health.stuck.waiting_rooms_not_cancelled }}
          </dd>
        </div>
        <div>
          <dt class="text-xs text-amber-100/70">
            {{ t('metrics.closeLatency') }}
          </dt><dd class="text-xl font-black">
            {{ secs(health.close_latency.p95_seconds) }}
          </dd>
        </div>
        <div>
          <dt class="text-xs text-amber-100/70">
            {{ t('metrics.queue') }} ({{ health.queue.name }})
          </dt><dd class="text-xl font-black">
            {{ num(health.queue.size) }}
          </dd>
        </div>
        <div>
          <dt class="text-xs text-amber-100/70">
            {{ t('metrics.pendingWords') }}
          </dt>
          <dd class="text-xl font-black">
            <span v-for="(w, locale) in health.pending_words" :key="locale" class="mr-3">{{ String(locale).toUpperCase() }} {{ w.pending }}/{{ w.cap }}</span>
          </dd>
        </div>
      </dl>
    </StopPanel>

    <!-- Partidas -->
    <StopPanel>
      <h2 class="mb-2 font-bold">
        {{ t('metrics.games') }}
      </h2>
      <dl class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
        <div>
          <dt class="text-xs text-amber-100/70">
            {{ t('metrics.games') }}
          </dt><dd class="text-xl font-black">
            {{ report.games }}
          </dd>
        </div>
        <div>
          <dt class="text-xs text-amber-100/70">
            {{ t('metrics.cancelled') }}
          </dt><dd class="text-xl font-black">
            {{ report.cancelled_games }}
          </dd>
        </div>
        <div>
          <dt class="text-xs text-amber-100/70">
            {{ t('metrics.players') }}
          </dt><dd class="text-xl font-black">
            {{ report.players }}
          </dd>
        </div>
        <div>
          <dt class="text-xs text-amber-100/70">
            {{ t('metrics.avgPlayers') }}
          </dt><dd class="text-xl font-black">
            {{ num(report.avg_players_per_game) }}
          </dd>
        </div>
        <div>
          <dt class="text-xs text-amber-100/70">
            {{ t('metrics.left') }}
          </dt><dd class="text-xl font-black">
            {{ report.players_left }}
          </dd>
        </div>
        <div>
          <dt class="text-xs text-amber-100/70">
            {{ t('metrics.rematches') }}
          </dt><dd class="text-xl font-black">
            {{ report.rematches }}
          </dd>
        </div>
      </dl>
    </StopPanel>

    <template v-if="hasGames">
      <StopPanel>
        <h2 class="mb-2 font-bold">
          {{ t('metrics.rounds') }}
        </h2>
        <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
          <div>
            <dt class="text-xs text-amber-100/70">
              {{ t('metrics.closedRounds') }}
            </dt><dd class="text-xl font-black">
              {{ report.rounds.closed }}
            </dd>
          </div>
          <div>
            <dt class="text-xs text-amber-100/70">
              {{ t('metrics.stopRate') }}
            </dt><dd class="text-xl font-black">
              {{ pct(report.rounds.stop_rate) }}
            </dd>
          </div>
          <div>
            <dt class="text-xs text-amber-100/70">
              {{ t('metrics.stopAfter') }}
            </dt><dd class="text-xl font-black">
              {{ secs(report.rounds.avg_stop_after_seconds) }}
            </dd>
          </div>
          <div>
            <dt class="text-xs text-amber-100/70">
              {{ t('metrics.penaltyRate') }}
            </dt><dd class="text-xl font-black">
              {{ pct(report.rounds.penalty_rate) }}
            </dd>
          </div>
        </dl>
      </StopPanel>

      <StopPanel>
        <h2 class="mb-2 font-bold">
          {{ t('metrics.answers') }}
        </h2>
        <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
          <div>
            <dt class="text-xs text-amber-100/70">
              {{ t('metrics.answers') }}
            </dt><dd class="text-xl font-black">
              {{ report.answers.total }}
            </dd>
          </div>
          <div>
            <dt class="text-xs text-amber-100/70">
              {{ t('metrics.fillRate') }}
            </dt><dd class="text-xl font-black">
              {{ pct(report.answers.fill_rate) }}
            </dd>
          </div>
          <div>
            <dt class="text-xs text-amber-100/70">
              {{ t('metrics.unknownRate') }}
            </dt><dd class="text-xl font-black">
              {{ pct(report.answers.unknown_rate) }}
            </dd>
          </div>
          <div>
            <dt class="text-xs text-amber-100/70">
              {{ t('metrics.invalidRate') }}
            </dt><dd class="text-xl font-black">
              {{ pct(report.answers.invalid_rate) }}
            </dd>
          </div>
        </dl>
        <div class="mt-3 grid gap-3 sm:grid-cols-2">
          <div>
            <h3 class="text-sm font-bold text-amber-100/80">
              {{ t('metrics.byStatus') }}
            </h3>
            <ul class="text-sm">
              <li v-for="[k, n] in entries(report.answers.by_status)" :key="k">
                {{ k }}: <strong>{{ n }}</strong>
              </li>
            </ul>
          </div>
          <div>
            <h3 class="text-sm font-bold text-amber-100/80">
              {{ t('metrics.byReason') }}
            </h3>
            <ul class="text-sm">
              <li v-for="[k, n] in entries(report.answers.by_reason)" :key="k">
                {{ k }}: <strong>{{ n }}</strong>
              </li>
            </ul>
          </div>
        </div>
      </StopPanel>

      <StopPanel>
        <h2 class="mb-2 font-bold">
          {{ t('metrics.letters') }}
        </h2>
        <table class="w-full text-left text-sm">
          <thead>
            <tr class="text-amber-100/70">
              <th>{{ t('metrics.letter') }}</th><th>{{ t('metrics.colRounds') }}</th><th>{{ t('metrics.colAnswers') }}</th><th>{{ t('metrics.colUnknown') }}</th><th>{{ t('metrics.colInvalid') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(row, letter) in report.letters" :key="letter">
              <td class="font-bold">
                {{ letter }}
              </td><td>{{ row.rounds }}</td><td>{{ row.answers }}</td>
              <td :class="row.unknown_rate > 0.5 && 'text-red-300'">
                {{ pct(row.unknown_rate) }}
              </td><td>{{ pct(row.invalid_rate) }}</td>
            </tr>
          </tbody>
        </table>
      </StopPanel>

      <StopPanel>
        <h2 class="mb-2 font-bold">
          {{ t('metrics.categories') }}
        </h2>
        <table class="w-full text-left text-sm">
          <thead>
            <tr class="text-amber-100/70">
              <th>{{ t('metrics.category') }}</th><th>{{ t('metrics.colAnswers') }}</th><th>{{ t('metrics.colUnknown') }}</th><th>{{ t('metrics.colInvalid') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(row, name) in report.categories" :key="name">
              <td class="font-bold">
                {{ name }}
              </td><td>{{ row.answers }}</td><td>{{ pct(row.unknown_rate) }}</td><td>{{ pct(row.invalid_rate) }}</td>
            </tr>
          </tbody>
        </table>
      </StopPanel>

      <StopPanel>
        <h2 class="mb-2 font-bold">
          {{ t('metrics.topUnknown') }}
        </h2>
        <p v-if="!report.top_unknown_words.length" class="text-amber-100/80">
          {{ t('metrics.empty') }}
        </p>
        <ul v-else class="flex flex-col gap-1 text-sm">
          <li v-for="w in report.top_unknown_words" :key="w.category + w.word">
            <strong>{{ w.word }}</strong> · {{ w.category }} · {{ t('metrics.times', { n: w.times }) }}
          </li>
        </ul>
      </StopPanel>
      <StopPanel>
        <h2 class="mb-2 font-bold">
          {{ t('metrics.reports') }}
        </h2>
        <p v-if="!report.reports.total" class="text-amber-100/80">
          {{ t('metrics.empty') }}
        </p>
        <template v-else>
          <p class="text-sm">
            {{ t('metrics.reportsTotal') }}: <strong>{{ report.reports.total }}</strong> ·
            {{ t('metrics.reportsHidden') }}: <strong>{{ report.reports.hidden_answers }}</strong> ·
            <span v-for="(n, reason) in report.reports.by_reason" :key="reason" class="mr-2">{{ t(`metrics.reason.${reason}`) }} = {{ n }}</span>
          </p>
          <h3 class="mt-2 text-sm font-bold">
            {{ t('metrics.reportsTop') }}
          </h3>
          <ul class="flex flex-col gap-1 text-sm">
            <li v-for="w in report.reports.top_words" :key="w.word">
              <strong>{{ w.word }}</strong> · {{ t('metrics.times', { n: w.times }) }}
            </li>
          </ul>
        </template>
      </StopPanel>
    </template>
    <StopPanel v-else>
      {{ t('metrics.empty') }}
    </StopPanel>

    <StopPanel>
      <h2 class="mb-2 font-bold">
        {{ t('metrics.invitations') }}
      </h2>
      <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
        <div>
          <dt class="text-xs text-amber-100/70">
            {{ t('metrics.sent') }}
          </dt><dd class="text-xl font-black">
            {{ report.invitations.sent }}
          </dd>
        </div>
        <div>
          <dt class="text-xs text-amber-100/70">
            {{ t('metrics.acceptance') }}
          </dt><dd class="text-xl font-black">
            {{ pct(report.invitations.acceptance_rate) }}
          </dd>
        </div>
        <div v-for="[k, n] in entries(report.invitations.by_status)" :key="k">
          <dt class="text-xs text-amber-100/70">
            {{ k }}
          </dt><dd class="text-xl font-black">
            {{ n }}
          </dd>
        </div>
      </dl>
    </StopPanel>

    <StopPanel>
      <h2 class="mb-2 font-bold">
        {{ t('metrics.dictionary') }}
      </h2>
      <ul class="flex flex-wrap gap-x-5 gap-y-1 text-sm">
        <li v-for="[k, n] in entries(report.dictionary)" :key="k">
          {{ k }}: <strong>{{ n }}</strong>
        </li>
      </ul>
    </StopPanel>
  </StopPage>
</template>
