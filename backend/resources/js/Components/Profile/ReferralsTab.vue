<template>
  <div class="referrals-layout">
    <div class="section-card">
      <div class="section-header">
        <span class="section-icon link-icon"><i class="fas fa-link" /></span>
        <h6>Tu enlace de invitación</h6>
      </div>

      <p class="link-hint">
        Comparte este enlace — cuando alguien se registre a través de él, ganarás XP.
      </p>

      <div class="link-row">
        <input
          class="link-input"
          type="text"
          :value="referralLink"
          readonly
          @focus="($event.target as HTMLInputElement)?.select()"
        >
        <button class="copy-btn" type="button" @click="copyLink">
          <i class="fas" :class="copied ? 'fa-check' : 'fa-copy'" />
          {{ copied ? 'Copiado' : 'Copiar' }}
        </button>
      </div>
    </div>

    <div class="section-card">
      <div class="section-header">
        <span class="section-icon people-icon"><i class="fas fa-user-friends" /></span>
        <h6>Tus referidos <span class="badge-count">{{ totalReferrals }}</span></h6>
      </div>

      <div v-if="summary && summary.total > 0" class="referral-summary">
        <span><b>{{ summary.verified }}</b> verificaron</span>
        <span><b>{{ summary.rewarded }}</b> con premio</span>
        <span v-if="summary.under_review"><b>{{ summary.under_review }}</b> en revisión</span>
        <span><b>{{ summary.xp }}</b> XP ganados</span>
      </div>

      <div v-if="loading && !referrals.length" class="referrals-loading">
        <i class="fas fa-spinner fa-spin" /> Cargando referidos...
      </div>

      <ul v-else-if="referrals.length" class="referral-list">
        <li v-for="r in referrals" :key="r.id" class="referral-item">
          <span class="referral-avatar">{{ r.username.charAt(0).toUpperCase() }}</span>
          <span class="referral-body">
            <span class="referral-name">@{{ r.username }}</span>
            <span class="referral-meta">{{ formatDate(r.joined_at) }}<template v-if="r.xp > 0"> · +{{ r.xp }} XP</template></span>
          </span>
          <span class="referral-status" :class="`st-${r.status}`">{{ statusLabel[r.status] }}</span>
        </li>
      </ul>
      <button
        v-if="hasMore"
        type="button"
        class="copy-btn load-more"
        :disabled="loading"
        @click="$emit('load-more')"
      >
        {{ loading ? 'Cargando…' : 'Ver más' }}
      </button>

      <div v-else class="empty-state">
        <div class="empty-icon">
          <i class="fas fa-user-plus" />
        </div>
        <p>Todavía no tienes referidos</p>
        <small>Comparte tu enlace para empezar a ganar XP</small>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { ref } from 'vue'

import type { ProfileReferral, ReferralStatus, ReferralSummary } from '@js/composables/useProfile'

defineProps<{
  referralLink: string
  referrals: ProfileReferral[]
  totalReferrals: number
  loading?: boolean
  summary?: ReferralSummary
  hasMore?: boolean
}>()

defineEmits<{ (e: 'load-more'): void }>()

const statusLabel: Record<ReferralStatus, string> = {
  registered: 'Sin verificar',
  verified: 'Verificado',
  rewarded: 'Premiado',
  under_review: 'En revisión',
  rejected: 'No premiado',
  revoked: 'Revertido'
}

const copied = ref(false)

async function copyLink() {
  const input = document.querySelector('.link-input') as HTMLInputElement | null
  if (!input) return
  try {
    await navigator.clipboard.writeText(input.value)
  } catch {
    input.select()
    document.execCommand('copy')
  }
  copied.value = true
  setTimeout(() => (copied.value = false), 2000)
}

function formatDate(dateString: string | null): string {
  if (!dateString) return 'Fecha no disponible'
  return new Date(dateString).toLocaleDateString('es-VE', { year: 'numeric', month: 'short', day: 'numeric' })
}
</script>

<style scoped>
.referrals-layout { display: flex; flex-direction: column; gap: 1rem; }

.section-card {
  background: var(--ds-surface);
  border-radius: 14px;
  border: 1px solid var(--ds-border);
  padding: 1.1rem 1.25rem;
}

.section-header { display: flex; align-items: center; gap: .6rem; margin-bottom: 1rem; }
.section-header h6 { margin: 0; font-size: .88rem; font-weight: 600; color: var(--ds-text); display: flex; align-items: center; gap: .4rem; }

.section-icon { width: 30px; height: 30px; border-radius: 8px; display: flex; align-items: center; justify-content: center; font-size: .8rem; flex-shrink: 0; }
.link-icon   { background: #eef2ff; color: #667eea; }
.people-icon { background: #e8f5e9; color: #11998e; }

.link-hint { font-size: .82rem; color: var(--ds-text-2); margin: 0 0 .85rem; }

.link-row { display: flex; gap: .6rem; }
.link-input {
  flex: 1;
  padding: .6rem .8rem;
  border-radius: 10px;
  border: 1px solid var(--ds-border);
  background: var(--ds-surface-2);
  color: var(--ds-text);
  font-size: .82rem;
}
.copy-btn {
  display: inline-flex;
  align-items: center;
  gap: .4rem;
  padding: .6rem 1rem;
  border-radius: 10px;
  border: none;
  background: linear-gradient(135deg, #667eea, #764ba2);
  color: #fff;
  font-size: .82rem;
  font-weight: 600;
  cursor: pointer;
  white-space: nowrap;
}
.copy-btn:hover { opacity: .92; }

.badge-count {
  display: inline-flex; align-items: center; justify-content: center;
  background: #667eea; color: #fff; font-size: .65rem; font-weight: 600;
  border-radius: 99px; padding: 1px 7px; margin-left: 4px;
}

.referral-summary { display: flex; flex-wrap: wrap; gap: .4rem 1rem; font-size: .78rem; color: var(--ds-text-2); margin-bottom: .6rem; }
.referral-item { align-items: center; }
.referral-status { margin-left: auto; font-size: .7rem; padding: .1rem .5rem; border-radius: 999px; background: var(--ds-surface-2, #eee); color: var(--ds-text-2); white-space: nowrap; }
.referral-status.st-rewarded { background: #d1fae5; color: #065f46; }
.referral-status.st-under_review { background: #fef3c7; color: #92400e; }
.referral-status.st-revoked, .referral-status.st-rejected { background: #fee2e2; color: #991b1b; }
.load-more { margin-top: .6rem; width: 100%; }
.referrals-loading { text-align: center; padding: 1.5rem 0; font-size: .82rem; color: var(--ds-text-2); }

.referral-list { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: .5rem; }
.referral-item {
  display: flex; align-items: center; gap: .7rem;
  padding: .6rem .7rem;
  background: var(--ds-surface-2);
  border-radius: 10px;
}
.referral-avatar {
  width: 34px; height: 34px; flex-shrink: 0; border-radius: 10px;
  display: flex; align-items: center; justify-content: center;
  font-weight: 700; color: #fff; font-size: .9rem;
  background: linear-gradient(135deg, #667eea, #764ba2);
}
.referral-body { display: flex; flex-direction: column; gap: .1rem; min-width: 0; }
.referral-name { font-weight: 600; color: var(--ds-text); font-size: .85rem; }
.referral-meta { font-size: .74rem; color: var(--ds-text-2); }

.empty-state { text-align: center; padding: 1.5rem 0; color: var(--ds-text-muted); }
.empty-icon {
  width: 56px; height: 56px; border-radius: 50%;
  background: var(--ds-surface-2);
  display: flex; align-items: center; justify-content: center;
  font-size: 1.4rem; margin: 0 auto .75rem;
}
.empty-state p { font-size: .88rem; margin: 0 0 .2rem; color: var(--ds-text-2); }
.empty-state small { font-size: .76rem; }
</style>
