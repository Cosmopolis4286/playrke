import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type { ReferralAwardPage, ReferralAwardRow } from '@js/types/growth/growth'

/** Premios de referido: cola de revisión (misma IP), historial y reversión. */
export function useReferralAwards() {
  const rows = ref<ReferralAwardRow[]>([])
  const hasMore = ref(false)
  const pendingReview = ref(0)
  const status = ref<'pending_review' | 'granted' | 'rejected' | 'revoked' | 'all'>('pending_review')
  const page = ref(1)
  const loading = ref(false)
  const error = ref<string | null>(null)

  async function load(reset = true): Promise<void> {
    if (reset) page.value = 1
    loading.value = true
    error.value = null
    try {
      const { data } = await backendClient.get<ReferralAwardPage>('/admin/referrals/awards', { params: { status: status.value, page: page.value } })
      rows.value = reset ? data.data : [...rows.value, ...data.data]
      hasMore.value = data.has_more
      pendingReview.value = data.pending_review
    } catch {
      error.value = 'No se pudieron cargar los premios.'
    } finally {
      loading.value = false
    }
  }

  async function loadMore(): Promise<void> {
    page.value += 1
    await load(false)
  }

  async function act(row: ReferralAwardRow, action: 'approve' | 'reject' | 'revoke', reason?: string): Promise<boolean> {
    try {
      await backendClient.post(`/admin/referrals/awards/${row.id}/${action}`, reason ? { reason } : {})
      await load(true)
      return true
    } catch {
      error.value = 'No se pudo completar la acción (¿ya fue revisado por otro administrador?).'
      return false
    }
  }

  return { rows, hasMore, pendingReview, status, loading, error, load, loadMore, act }
}
