import { ref } from 'vue'
import axios from 'axios'
import { showToast } from '@js/utils/toast'
import type { Listing, MyListing, MySale, Paginated } from '@js/types/marketplace/listing'

/**
 * Listado de listings activos del Marketplace P2P. Ver
 * MARKETPLACE_ARCHITECTURE_AUDIT.md — mismo patrón que useOpportunityFeed.
 */
export function useMarketplace(initial: Paginated<Listing> | null = null) {
  const listings = ref<Paginated<Listing> | null>(initial)
  const loading   = ref(false)
  const buying    = ref<string | null>(null)
  const error     = ref<string | null>(null)

  async function refresh() {
    loading.value = true
    error.value = null
    try {
      const { data } = await axios.get<Paginated<Listing>>('/marketplace/fetch-list')
      listings.value = data
    } catch {
      error.value = 'No se pudieron cargar los listings del marketplace.'
    } finally {
      loading.value = false
    }
  }

  async function buy(listing: Listing, quantity: number = 1): Promise<{ success: boolean; message: string }> {
    buying.value = listing.id
    try {
      const { data } = await axios.post(`/marketplace/listings/${listing.id}/buy`, { quantity })
      await refresh()
      const message = data.message ?? 'Compra completada.'
      showToast(message, 'success')
      return { success: true, message }
    } catch (e: any) {
      const message = e?.response?.data?.message ?? 'No se pudo completar la compra.'
      showToast(message, 'error')
      return { success: false, message }
    } finally {
      buying.value = null
    }
  }

  const myListings = ref<MyListing[]>([])
  const mySales = ref<MySale[]>([])
  const loadingMine = ref(false)

  async function loadMine(kind: 'listings' | 'sales') {
    loadingMine.value = true
    try {
      if (kind === 'listings') {
        const { data } = await axios.get<Paginated<MyListing>>('/marketplace/listings/mine')
        myListings.value = data.data
      } else {
        const { data } = await axios.get<Paginated<MySale>>('/marketplace/sales/mine')
        mySales.value = data.data
      }
    } catch {
      showToast('No se pudo cargar la información.', 'error')
    } finally {
      loadingMine.value = false
    }
  }

  async function cancelListing(id: string): Promise<boolean> {
    try {
      const { data } = await axios.delete(`/marketplace/listings/${id}`)
      showToast(data.message ?? 'Listing cancelado.', 'success')
      await loadMine('listings')
      return true
    } catch (e: any) {
      showToast(e?.response?.data?.message ?? 'No se pudo cancelar.', 'error')
      return false
    }
  }

  return { listings, loading, buying, error, refresh, buy, myListings, mySales, loadingMine, loadMine, cancelListing }
}
