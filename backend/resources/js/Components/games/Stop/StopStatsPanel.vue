<script setup lang="ts">
import { computed, onMounted } from 'vue'
import { stopText } from '@js/composables/games/stop/stopText'
import { useStopStats } from '@js/composables/games/stop/useStopStats'
import StopPanel from '@js/Components/games/Stop/StopPanel.vue'

const props = defineProps<{ uiLocale: string }>()
const t = stopText(props.uiLocale)
const { me, board, meId, minGames, failed, load } = useStopStats()

const pct = (n: number): string => `${Math.round(n * 100)}%`
const cards = computed(() => me.value
  ? [
    { label: t('stats.played'), value: String(me.value.games_played) },
    { label: t('stats.won'), value: String(me.value.games_won) },
    { label: t('stats.winRate'), value: pct(me.value.win_rate) },
    { label: t('stats.points'), value: me.value.total_points.toLocaleString(props.uiLocale) },
    { label: t('stats.best'), value: String(me.value.best_game_score) },
    { label: t('stats.validRate'), value: pct(me.value.valid_rate) },
    { label: t('stats.stops'), value: String(me.value.stops_pressed) }
  ]
  : [])

onMounted(load)
</script>

<template>
  <StopPanel>
    <h2 class="mb-2 text-lg font-bold">
      {{ t('stats.title') }}
    </h2>
    <p v-if="failed" role="alert" class="text-red-200">
      {{ t('stats.loadFailed') }}
    </p>
    <template v-else-if="me">
      <p v-if="me.games_played === 0" class="text-amber-100/70">
        {{ t('stats.noGames') }}
      </p>
      <template v-else>
        <dl class="grid grid-cols-2 gap-2 sm:grid-cols-4">
          <div v-for="c in cards" :key="c.label" class="rounded-xl bg-white/5 p-3 text-center">
            <dt class="text-xs uppercase text-amber-100/70">
              {{ c.label }}
            </dt>
            <dd class="text-xl font-black">
              {{ c.value }}
            </dd>
          </div>
        </dl>
        <p class="mt-2 text-sm text-amber-100/80">
          {{ me.rank ? t('stats.rank', { n: me.rank }) : t('stats.needGames', { n: minGames }) }}
        </p>
      </template>

      <h3 class="mb-1 mt-4 font-bold">
        {{ t('stats.leaderboard') }}
      </h3>
      <p v-if="board.length === 0" class="text-amber-100/70">
        {{ t('stats.emptyBoard') }}
      </p>
      <table v-else class="w-full text-left text-sm">
        <thead class="text-xs uppercase text-amber-100/60">
          <tr>
            <th scope="col" class="w-8">
              #
            </th>
            <th scope="col">
              {{ t('stats.colPlayer') }}
            </th>
            <th scope="col" class="text-right">
              {{ t('stats.colWins') }}
            </th>
            <th scope="col" class="text-right">
              {{ t('stats.colGames') }}
            </th>
            <th scope="col" class="text-right">
              {{ t('stats.colPoints') }}
            </th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="e in board" :key="e.user_id" :class="e.user_id === meId ? 'font-black text-amber-300' : ''">
            <td>{{ e.rank }}</td>
            <td>{{ e.name }}<span v-if="e.user_id === meId" class="ml-1 text-xs">({{ t('stats.you') }})</span></td>
            <td class="text-right">
              {{ e.games_won }}
            </td>
            <td class="text-right">
              {{ e.games_played }}
            </td>
            <td class="text-right">
              {{ e.total_points.toLocaleString(uiLocale) }}
            </td>
          </tr>
        </tbody>
      </table>
    </template>
  </StopPanel>
</template>
