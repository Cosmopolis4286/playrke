<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { Head } from '@inertiajs/vue3'
import { useStopGame } from '@js/composables/games/stop/useStopGame'
import { stopApi } from '@js/composables/games/stop/stopApi'
import { stopText } from '@js/composables/games/stop/stopText'
import { useStopSounds } from '@js/composables/games/stop/useStopSounds'
import StopPage from '@js/Components/games/Stop/StopPage.vue'
import StopPanel from '@js/Components/games/Stop/StopPanel.vue'
import StopTimer from '@js/Components/games/Stop/StopTimer.vue'

const props = defineProps<{ gameId: string; userId: string; uiLocale: string }>()
const t = stopText(props.uiLocale)
const g = useStopGame(props.gameId, t, props.userId)
const sounds = useStopSounds()

// Sonidos: arranque de ronda, últimos 5 segundos, ¡STOP! y revisión. Solo suenan cuando el estado cambia en vivo.
watch(() => g.round.value?.id, (id, old) => { if (id && old && id !== old) sounds.play('start') })
watch(() => g.round.value?.status, (st, old) => {
  if (st === 'stopped' && old === 'open') sounds.play('stop')
  if (st === 'closed' && old && old !== 'closed') sounds.play('reveal')
})
watch(() => g.remaining.value, (s) => { if (g.writing.value && s >= 1 && s <= 5) sounds.play('tick') })
/** Abandonó la partida en curso: ve la ronda pero ya no responde. */
const iLeft = computed(() => g.standings.value.some((s) => s.user_id === props.userId && s.left === true))

function leaveMidGame(): void {
  if (window.confirm(t('play.leaveGameConfirm'))) void g.leaveGame()
}
// Las ayudas en español (nombre de categoría y traducción de la palabra) solo tienen sentido en una interfaz en español.
const showSpanishHelp = props.uiLocale === 'es'

const inviteName = ref('')
const inviteBusy = ref(false)
const inviteMessage = ref<{ ok: boolean; text: string } | null>(null)

/** Solo el anfitrión: invita por nombre de usuario (también a una sala privada). */
async function invite(): Promise<void> {
  const name = inviteName.value.trim()
  if (!name || inviteBusy.value) return
  inviteBusy.value = true
  const res = await stopApi.invite(props.gameId, name)
  inviteBusy.value = false
  inviteMessage.value = res.ok
    ? { ok: true, text: t('play.inviteSent', { name }) }
    : { ok: false, text: res.data.message ?? t('play.inviteFailed') }
  if (res.ok) inviteName.value = ''
}

/** Casillas de la ronda: al empezar a escribir se enfoca la primera vacía y Enter pasa a la siguiente (la última pulsa ¡STOP! si puede). */
const inputs = ref<HTMLInputElement[]>([])
function setInput(el: unknown, index: number): void {
  if (el instanceof HTMLInputElement) inputs.value[index] = el
}
watch(() => g.writing.value, async (writing) => {
  if (!writing || iLeft.value) return
  await nextTick()
  const empty = (g.round.value?.categories ?? []).findIndex((c) => !(g.answers.value[c.id] ?? '').trim())
  inputs.value[Math.max(0, empty)]?.focus()
})
function onEnter(index: number): void {
  const next = inputs.value[index + 1]
  if (next) next.focus()
  else if (g.allFilled.value && g.stopReady.value && g.round.value?.status !== 'stopped' && !g.stopping.value) void g.pressStop()
}

const REPORT_REASONS = ['offensive', 'spam', 'other'] as const
const reportingId = ref<string | null>(null)

async function sendReport(answerId: string, reason: (typeof REPORT_REASONS)[number]): Promise<void> {
  reportingId.value = null
  await g.reportAnswer(answerId, reason)
}

const myResult = computed(() => g.reveal.value?.round_totals[props.userId])
const nameOf = computed(() => Object.fromEntries(g.standings.value.map((s) => [s.user_id, s.name])))
const stopperName = computed(() => (g.reveal.value?.stopper_id ? nameOf.value[g.reveal.value.stopper_id] : null))
const roundTotal = computed(() => (g.round.value ? Math.max(1, Math.round((g.round.value.ends_at_ms - g.round.value.started_at_ms) / 1000)) : 1))
const medals = ['🥇', '🥈', '🥉']

const STATUS_TONE: Record<string, string> = {
  valid: 'text-green-300', invalid: 'text-red-300', pending_review: 'text-amber-300', pending: 'text-amber-300'
}

/** Mi respuesta primero, luego por puntos (las que más suman arriba) y por nombre. */
function answersFor(categoryId: string) {
  return (g.reveal.value?.answers ?? [])
    .filter((a) => a.category_id === categoryId)
    .sort((a, b) => Number(b.user_id === props.userId) - Number(a.user_id === props.userId) || b.points - a.points || a.user_name.localeCompare(b.user_name))
}
/** Por qué una respuesta no sumó (o está en revisión), traducido; vacío si es válida o no hay motivo conocido. */
function reasonText(a: { status: string; reason?: string | null }): string {
  if (a.status === 'valid' && a.reason !== 'unknown_word_consensus') return ''
  const key = `reason.${a.reason ?? ''}`
  return a.reason ? t(key, { letter: g.round.value?.letter ?? '' }) : ''
}
function medal(position: number | null): string {
  return position !== null && position >= 1 && position <= 3 ? medals[position - 1] : `${position ?? '·'}.`
}
</script>

<template>
  <Head title="Stop" />
  <StopPage width="medium" :home-label="t('home')">
    <p v-if="g.error.value" role="alert" class="rounded-lg border-2 border-red-400 bg-red-500/20 p-3 text-red-100">
      {{ g.error.value }}
    </p>
    <button
      type="button"
      class="self-end rounded-lg border border-white/20 px-3 py-2 text-sm sm:py-1"
      :aria-pressed="sounds.enabled.value"
      :aria-label="sounds.enabled.value ? t('sound.on') : t('sound.off')"
      @click="sounds.toggle"
    >
      {{ sounds.enabled.value ? '🔊' : '🔇' }}
    </button>
    <p v-if="!g.connected.value" role="status" class="rounded-lg border-2 border-amber-400 bg-amber-500/20 p-3 text-center text-amber-100">
      {{ t('play.offline') }}
    </p>
    <p v-if="g.room.value?.practice" role="status" class="rounded-lg border border-amber-300/40 bg-amber-400/10 px-3 py-1 text-center text-sm font-bold text-amber-200">
      {{ t('practice.badge') }}
    </p>
    <p v-if="g.spectating.value" role="status" class="flex flex-wrap items-center justify-between gap-2 rounded-lg border-2 border-sky-400/60 bg-sky-500/15 p-3 text-sky-100">
      <span><strong class="mr-2 rounded-full bg-sky-400 px-2 py-0.5 text-xs font-black uppercase text-[#06202e]">{{ t('spectate.badge') }}</strong>{{ t('spectate.notice') }}</span>
      <a href="/stop" class="rounded-lg border border-sky-300/60 px-3 py-1 text-sm font-bold">{{ t('spectate.leave') }}</a>
    </p>
    <!-- Expulsado de la sala -->
    <StopPanel v-if="g.removed.value" tone="warning">
      <p class="mb-3 text-center text-lg font-bold" role="alert">
        {{ t('play.removed') }}
      </p>
      <a href="/stop" class="block rounded-xl bg-amber-400 p-3 text-center text-lg font-black text-[#1f1030]">{{ t('play.playAgain') }}</a>
    </StopPanel>

    <p v-else-if="g.loading.value" class="text-center text-lg">
      {{ t('play.loading') }}
    </p>

    <!-- Sala de espera -->
    <StopPanel v-else-if="g.status.value === 'waiting'">
      <h1 class="mb-1 text-xl font-bold">
        {{ g.room.value?.title ?? t('play.waitingRoom') }}
      </h1>
      <p v-if="g.room.value?.code" class="mb-3 text-amber-100">
        {{ t('play.inviteCode') }} <strong class="select-all text-2xl tracking-widest text-amber-300">{{ g.room.value.code }}</strong>
      </p>
      <ul class="mb-3 flex flex-wrap gap-2">
        <li v-for="s in g.standings.value" :key="s.user_id" class="flex items-center gap-2 rounded-full bg-white/10 px-3 py-1">
          {{ s.name }}
          <button
            v-if="g.room.value?.is_host && s.user_id !== userId"
            type="button"
            class="flex h-8 w-8 items-center justify-center rounded-full bg-red-600/80 text-sm font-bold leading-none text-white"
            :aria-label="t('play.kick', { name: s.name })"
            :title="t('play.kick', { name: s.name })"
            @click="g.kick(s.user_id)"
          >
            ✕
          </button>
        </li>
      </ul>
      <form v-if="g.room.value?.is_host" class="mb-3 flex flex-col gap-2" @submit.prevent="invite">
        <label for="stop-invite" class="font-bold">{{ t('play.invitePlayer') }}</label>
        <div class="flex gap-2">
          <input
            id="stop-invite"
            v-model="inviteName"
            maxlength="30"
            autocomplete="off"
            :placeholder="t('play.inviteUsername')"
            class="min-w-0 flex-1 rounded-lg border-2 bg-white p-2 text-base"
          >
          <button class="rounded-lg bg-amber-400 px-4 py-2 font-black text-[#1f1030] disabled:opacity-50" :disabled="inviteBusy || !inviteName.trim()">
            {{ t('play.inviteSend') }}
          </button>
        </div>
        <p
          v-if="inviteMessage"
          :role="inviteMessage.ok ? 'status' : 'alert'"
          :class="inviteMessage.ok ? 'text-green-300' : 'text-red-300'"
          class="text-sm"
        >
          {{ inviteMessage.text }}
        </p>
      </form>
      <p class="mb-3 text-sm text-amber-100/80">
        {{ t('play.minPlayers') }}
      </p>
      <button v-if="g.room.value?.is_host" class="w-full rounded-xl bg-green-500 p-3 text-lg font-black text-[#0b2a14]" @click="g.start">
        {{ t('play.start') }}
      </button>
      <p v-else class="text-center text-amber-100/80" role="status">
        {{ t('play.waitingHost') }}
      </p>
      <button class="mt-3 w-full rounded-xl border-2 border-white/30 p-2 font-bold" @click="g.leaveRoom">
        {{ g.room.value?.is_host ? t('play.cancelRoom') : t('play.leaveRoom') }}
      </button>
      <button v-if="g.room.value?.is_host && g.standings.value.length > 1" class="mt-2 w-full rounded-xl border-2 border-white/30 p-2 text-sm font-bold" @click="g.leaveGame">
        {{ t('play.passHostAndLeave') }}
      </button>
    </StopPanel>

    <!-- Sala cancelada -->
    <StopPanel v-else-if="g.status.value === 'cancelled'" tone="warning">
      <p class="mb-3 text-center text-lg font-bold" role="status">
        {{ t('play.cancelled') }}
      </p>
      <a href="/stop" class="block rounded-xl bg-amber-400 p-3 text-center text-lg font-black text-[#1f1030]">{{ t('play.playAgain') }}</a>
    </StopPanel>

    <!-- Fin -->
    <StopPanel v-else-if="g.status.value === 'finished'" tone="warning">
      <h1 class="mb-3 text-center text-2xl font-black">
        {{ t('play.finalResults') }}
      </h1>
      <ol class="flex flex-col gap-2">
        <li
          v-for="s in g.standings.value"
          :key="s.user_id"
          class="flex justify-between rounded-xl bg-white/10 p-3 text-lg"
          :class="s.user_id === userId && 'ring-2 ring-amber-300'"
        >
          <span>{{ medal(s.position) }} {{ s.name }}</span><strong>{{ t('play.pts', { n: s.total_score }) }}</strong>
        </li>
      </ol>
      <div v-if="g.rewards.value" class="mt-4 rounded-xl bg-green-500/20 p-3 text-center" role="status">
        <p class="text-lg font-black">
          {{ t('play.xpEarned', { n: g.rewards.value.xp }) }}
        </p>
        <p v-for="a in g.rewards.value.achievements" :key="a" class="text-sm font-bold text-amber-200">
          🏆 {{ t('play.achievement', { name: a }) }}
        </p>
      </div>
      <button v-if="g.rematchGameId.value && !iLeft && !g.spectating.value && !g.room.value?.practice" class="mt-4 w-full rounded-xl bg-green-500 p-3 text-lg font-black text-[#0b2a14]" @click="g.joinRematch">
        {{ t('play.joinRematch') }}
      </button>
      <button v-else-if="g.room.value?.is_host && !g.rematchGameId.value && !g.spectating.value && !g.room.value?.practice" class="mt-4 w-full rounded-xl bg-green-500 p-3 text-lg font-black text-[#0b2a14]" @click="g.startRematch">
        {{ t('play.rematch') }}
      </button>
      <p v-else-if="!iLeft && !g.rematchGameId.value && !g.spectating.value && !g.room.value?.practice" class="mt-4 text-center text-sm text-amber-100/80" role="status">
        {{ t('play.rematchWaiting') }}
      </p>
      <a href="/stop" class="mt-3 block rounded-xl bg-amber-400 p-3 text-center text-lg font-black text-[#1f1030]">{{ t('play.playAgain') }}</a>
    </StopPanel>

    <!-- Ronda -->
    <template v-else-if="g.round.value">
      <StopPanel>
        <div class="flex items-center justify-between gap-3">
          <div>
            <p class="text-sm uppercase tracking-wider text-amber-100/70">
              {{ t('play.round', { n: g.round.value.number }) }}
            </p>
            <h1 class="text-base font-bold">
              {{ t('play.letter') }}
            </h1>
          </div>
          <span
            :key="g.round.value.id"
            class="stop-pop flex h-20 w-20 items-center justify-center rounded-2xl bg-amber-400 text-5xl font-black text-[#1f1030]"
            role="img"
            :aria-label="`${t('play.letterOfRound')}: ${g.round.value.letter}`"
          >{{ g.round.value.letter }}</span>
        </div>
        <StopTimer
          v-if="g.round.value.status !== 'closed' && g.countdown.value === 0"
          class="mt-3"
          :seconds="g.remaining.value"
          :total="roundTotal"
          :label="t('timer.label', { n: g.remaining.value })"
        />
        <p v-if="g.countdown.value > 0" class="mt-3 text-center text-3xl font-black" role="status">
          {{ t('play.getReady', { n: g.countdown.value }) }}
        </p>
        <p v-else-if="g.round.value.status === 'stopped' && g.remaining.value > 0" class="stop-flash mt-3 text-center text-lg font-bold text-red-300" role="status">
          {{ t('play.stopped') }}
        </p>
        <p v-else-if="g.round.value.status !== 'closed' && g.remaining.value === 0" class="mt-3 text-center text-lg font-bold text-amber-300" role="status">
          {{ t('play.calculating') }}
        </p>
      </StopPanel>

      <StopPanel v-if="g.round.value.status !== 'closed' && g.spectating.value">
        <ul class="flex flex-wrap gap-2">
          <li v-for="c in g.round.value.categories" :key="c.id" class="rounded-full bg-white/10 px-3 py-1 font-bold">
            {{ c.name }}<small v-if="showSpanishHelp && c.name_es && c.name_es !== c.name" class="ml-1 font-normal text-amber-100/70">({{ c.name_es }})</small>
          </li>
        </ul>
      </StopPanel>

      <StopPanel v-else-if="g.round.value.status !== 'closed'">
        <p v-if="iLeft" class="mb-3 text-center font-bold text-amber-300" role="status">
          {{ t('play.youLeft') }}
        </p>
        <div class="flex flex-col gap-3">
          <label v-for="(c, index) in g.round.value.categories" :key="c.id" class="flex flex-col gap-1">
            <span class="font-bold">{{ c.name }}<small v-if="showSpanishHelp && c.name_es && c.name_es !== c.name" class="ml-1 font-normal text-amber-100/70">({{ c.name_es }})</small></span>
            <input
              :ref="(el) => setInput(el, index)"
              :value="g.answers.value[c.id] ?? ''"
              :disabled="!g.writing.value || iLeft"
              :enterkeyhint="index < g.round.value.categories.length - 1 ? 'next' : 'go'"
              maxlength="80"
              autocomplete="off"
              autocapitalize="off"
              spellcheck="false"
              class="w-full rounded-lg border-2 bg-white p-3 text-lg disabled:bg-white/40"
              @input="g.setAnswer(c.id, ($event.target as HTMLInputElement).value)"
              @blur="g.flushPending"
              @keydown.enter.prevent="onEnter(index)"
            >
          </label>
          <button
            class="sticky bottom-3 rounded-xl bg-red-600 p-4 text-2xl font-black tracking-widest text-white shadow-lg disabled:opacity-40"
            :disabled="iLeft || !g.writing.value || !g.allFilled.value || !g.stopReady.value || g.round.value.status === 'stopped' || g.stopping.value"
            @click="g.pressStop"
          >
            {{ t('play.stopBtn') }}
          </button>
          <button v-if="!iLeft" class="rounded-xl border-2 border-white/30 p-2 text-sm font-bold" @click="leaveMidGame">
            {{ t('play.leaveGame') }}
          </button>
          <a v-else href="/stop" class="rounded-xl border-2 border-white/30 p-2 text-center text-sm font-bold">{{ t('play.backToStop') }}</a>
          <p v-if="g.writing.value && g.allFilled.value && !g.stopReady.value" class="text-center text-sm text-amber-100/70">
            {{ t('play.stopWait') }}
          </p>
          <p v-else-if="g.writing.value && !g.allFilled.value" class="text-center text-sm text-amber-100/70">
            {{ t('play.fillAll') }}
          </p>
        </div>
      </StopPanel>

      <!-- Revisión -->
      <template v-else-if="g.reveal.value">
        <StopPanel tone="warning">
          <p v-if="stopperName">
            {{ t('play.pressedBy') }} <strong>{{ stopperName }}</strong> ({{ g.reveal.value.stop_adjustment > 0 ? '+' : '' }}{{ g.reveal.value.stop_adjustment }})
          </p>
          <p v-if="myResult !== undefined" class="text-xl">
            {{ t('play.yourRound') }} <strong>{{ t('play.pts', { n: myResult }) }}</strong>
          </p>
        </StopPanel>
        <StopPanel v-for="c in g.round.value.categories" :key="c.id">
          <h2 class="mb-2 font-bold">
            {{ c.name }}
          </h2>
          <ul class="flex flex-col gap-2">
            <li
              v-for="a in answersFor(c.id)"
              :key="a.user_id"
              class="flex flex-wrap items-center justify-between gap-2 rounded-lg p-2"
              :class="a.user_id === userId ? 'bg-amber-400/15 ring-1 ring-amber-300/60' : 'bg-white/5'"
            >
              <span>
                <strong>{{ a.user_name }}:</strong> {{ a.text }}<em v-if="showSpanishHelp && a.translation_es && a.translation_es.toLowerCase() !== a.text.toLowerCase()" class="text-amber-100/80"> = {{ a.translation_es }}</em>
                <small class="ml-1" :class="STATUS_TONE[a.status]">{{ t(`play.status.${a.status}`) }}</small>
                <small v-if="reasonText(a)" class="ml-1 text-amber-100/70">· {{ reasonText(a) }}</small>
              </span>
              <span class="flex items-center gap-2">
                <span
                  v-if="a.word_id && a.user_id !== userId && !g.spectating.value"
                  class="inline-flex gap-1"
                  role="group"
                  :aria-label="t('play.voteGroup')"
                >
                  <button
                    type="button"
                    :class="['rounded-lg border-2 px-2 py-1 text-sm', g.myVotes.value[a.word_id] === 'approve' && 'bg-green-500/30']"
                    :aria-pressed="g.myVotes.value[a.word_id] === 'approve'"
                    @click="g.vote(a.word_id, 'approve')"
                  >{{ t('play.voteYes') }}</button>
                  <button
                    type="button"
                    :class="['rounded-lg border-2 px-2 py-1 text-sm', g.myVotes.value[a.word_id] === 'reject' && 'bg-red-500/30']"
                    :aria-pressed="g.myVotes.value[a.word_id] === 'reject'"
                    @click="g.vote(a.word_id, 'reject')"
                  >{{ t('play.voteNo') }}</button>
                </span>
                <span v-if="a.user_id !== userId && a.text !== '•••' && !g.spectating.value" class="inline-flex items-center gap-1">
                  <small v-if="g.reported.value[a.id]" class="text-amber-100/70" role="status">{{ t('play.reported') }}</small>
                  <button
                    v-else-if="reportingId !== a.id"
                    type="button"
                    class="rounded-lg border border-white/20 px-2 py-1 text-xs"
                    :aria-label="t('play.report')"
                    @click="reportingId = a.id"
                  >⚑ {{ t('play.report') }}</button>
                  <span
                    v-else
                    class="inline-flex flex-wrap gap-1"
                    role="group"
                    :aria-label="t('play.reportWhy')"
                  >
                    <button
                      v-for="r in REPORT_REASONS"
                      :key="r"
                      type="button"
                      class="rounded-lg border border-red-300/50 px-2 py-1 text-xs"
                      @click="sendReport(a.id, r)"
                    >{{ t(`play.report.${r}`) }}</button>
                  </span>
                </span>
                <strong class="w-12 text-right text-lg">{{ a.points }}</strong>
              </span>
            </li>
          </ul>
        </StopPanel>
        <StopPanel>
          <h2 class="mb-2 font-bold">
            {{ t('play.scoreboard') }}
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
          <p class="mt-2 text-sm text-amber-100/70" role="status">
            {{ g.nextIn.value > 0 ? t(g.reveal.value.is_last_round ? 'play.finalIn' : 'play.nextRoundIn', { n: g.nextIn.value }) : t('play.nextRound') }}
          </p>
        </StopPanel>
      </template>
    </template>
  </StopPage>
</template>

<style scoped>
.stop-pop { animation: stop-pop 0.45s ease-out; }
.stop-flash { animation: stop-flash 0.5s ease-out; }
@keyframes stop-pop { 0% { transform: scale(0.4) rotate(-8deg); opacity: 0; } 70% { transform: scale(1.12); } 100% { transform: scale(1); opacity: 1; } }
@keyframes stop-flash { 0% { transform: scale(1.25); opacity: 0.3; } 100% { transform: scale(1); opacity: 1; } }
@media (prefers-reduced-motion: reduce) { .stop-pop, .stop-flash { animation: none; } }
</style>
