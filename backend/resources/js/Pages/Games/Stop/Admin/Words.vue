<script setup lang="ts">
import { ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import { stopApi } from '@js/composables/games/stop/stopApi'
import { stopText } from '@js/composables/games/stop/stopText'
import StopPage from '@js/Components/games/Stop/StopPage.vue'
import StopPanel from '@js/Components/games/Stop/StopPanel.vue'

interface PendingWord { id: string; word: string; locale: string; letter: string; category: string; approvals: number; rejections: number }

const props = defineProps<{ words: PendingWord[]; uiLocale: string }>()
const t = stopText(props.uiLocale)
const list = ref<PendingWord[]>([...props.words])
const error = ref<string | null>(null)

async function decide(id: string, status: 'approved' | 'rejected'): Promise<void> {
  error.value = null
  const res = await stopApi.moderate(id, status)
  if (res.ok) list.value = list.value.filter((w) => w.id !== id)
  else error.value = res.data.message ?? t('admin.decideFailed')
}
</script>

<template>
  <Head :title="`Stop · ${t('admin.title')}`" />
  <StopPage width="medium" :home-label="t('home')">
    <template #aside>
      <a href="/stop/admin/metrics" class="text-sm font-bold text-amber-200 underline">{{ t('metrics.title') }}</a>
    </template>
    <h1 class="text-2xl font-bold">
      {{ t('admin.title') }}
    </h1>
    <p v-if="error" role="alert" class="rounded-lg border-2 border-red-400 bg-red-500/20 p-3 text-red-100">
      {{ error }}
    </p>
    <StopPanel v-if="list.length === 0">
      {{ t('admin.empty') }}
    </StopPanel>
    <StopPanel v-for="w in list" :key="w.id">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <strong class="text-lg">{{ w.word }}</strong>
          <span class="ml-2 text-sm text-amber-100/70">{{ w.category }} · {{ w.locale.toUpperCase() }} · {{ t('admin.letter', { l: w.letter }) }}</span>
          <div class="text-sm">
            👍 {{ w.approvals }} · 👎 {{ w.rejections }}
          </div>
        </div>
        <div class="flex gap-2">
          <button class="rounded-lg bg-green-500 px-3 py-2 font-bold text-[#0b2a14]" @click="decide(w.id, 'approved')">
            {{ t('admin.approve') }}
          </button>
          <button class="rounded-lg bg-red-600 px-3 py-2 font-bold text-white" @click="decide(w.id, 'rejected')">
            {{ t('admin.reject') }}
          </button>
        </div>
      </div>
    </StopPanel>
  </StopPage>
</template>
