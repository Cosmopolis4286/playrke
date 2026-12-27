<script setup lang="ts">
/**
 * Marketplace P2P — listado de activos publicados por otros jugadores.
 * Ver MARKETPLACE_ARCHITECTURE_AUDIT.md. Comprar dispara settlement
 * automático (create->fund->lockAsset->release) en la misma request —
 * ver MarketplaceController::buy().
 */
import { onMounted, ref } from 'vue'
import { useMarketplace } from '@js/composables/marketplace/useMarketplace'
import { showToastConfirmAction } from '@js/utils/toastNotify'
import type { Listing, Paginated } from '@js/types/marketplace/listing'

const props = defineProps<{ listings: Paginated<Listing> }>()

const { listings, loading, buying, error, refresh, buy, myListings, mySales, loadingMine, loadMine, cancelListing } = useMarketplace(props.listings)
const tab = ref<'market' | 'listings' | 'sales'>('market')

async function selectTab(t: 'market' | 'listings' | 'sales') {
  tab.value = t
  if (t !== 'market') await loadMine(t)
}
const feedback = ref<{ type: 'success' | 'error'; message: string } | null>(null)

onMounted(() => {
  refresh()
})

async function handleBuy(listing: Listing) {
  const confirmed = await showToastConfirmAction({
    title: 'Confirmar compra',
    text: `Vas a comprar "${listing.asset?.name ?? 'este activo'}" por ${listing.price} ${listing.currency?.code ?? ''}. El pago se procesa de inmediato y no se puede deshacer.`,
    icon: 'warning',
    confirmButtonText: 'Sí, comprar'
  })
  if (!confirmed) return

  const result = await buy(listing)
  feedback.value = { type: result.success ? 'success' : 'error', message: result.message }
}
</script>

<template>
  <div class="marketplace-page">
    <div class="marketplace-header">
      <div>
        <h1 class="marketplace-title">
          <i class="fas fa-store" /> Marketplace
        </h1>
        <p class="marketplace-sub">
          Compra y vende activos digitales de otros jugadores
        </p>
      </div>
      <button
        class="marketplace-refresh"
        :class="{ 'marketplace-refresh--spin': loading }"
        :disabled="loading"
        @click="refresh"
      >
        <i class="fas fa-sync-alt" /> Actualizar
      </button>
    </div>

    <div class="marketplace-tabs">
      <button :class="{ active: tab === 'market' }" @click="selectTab('market')">
        Mercado
      </button>
      <button :class="{ active: tab === 'listings' }" @click="selectTab('listings')">
        Mis publicaciones
      </button>
      <button :class="{ active: tab === 'sales' }" @click="selectTab('sales')">
        Mis ventas
      </button>
    </div>

    <div v-if="tab === 'listings'" class="marketplace-mine">
      <div v-if="loadingMine" class="marketplace-state">
        <span class="marketplace-spinner" />
      </div>
      <p v-else-if="!myListings.length" class="marketplace-state">
        Aún no has publicado nada.
      </p>
      <table v-else class="marketplace-table">
        <thead><tr><th>Activo</th><th>Cant.</th><th>Precio</th><th>Estado</th><th>Vence</th><th /></tr></thead>
        <tbody>
          <tr v-for="l in myListings" :key="l.id">
            <td>{{ l.asset.name }}</td>
            <td>{{ l.quantity }}</td>
            <td>{{ l.currency.symbol }}{{ l.price.toFixed(2) }}</td>
            <td>{{ l.status }}</td>
            <td>{{ l.expires_at ? new Date(l.expires_at).toLocaleString() : '—' }}</td>
            <td>
              <button v-if="l.status === 'ACTIVE'" class="marketplace-link" @click="cancelListing(l.id)">
                Cancelar
              </button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <div v-else-if="tab === 'sales'" class="marketplace-mine">
      <div v-if="loadingMine" class="marketplace-state">
        <span class="marketplace-spinner" />
      </div>
      <p v-else-if="!mySales.length" class="marketplace-state">
        Aún no tienes ventas liquidadas.
      </p>
      <table v-else class="marketplace-table">
        <thead><tr><th>Fecha</th><th>Activo</th><th>Cant.</th><th>Comprador</th><th>Total</th><th>Comisión</th><th>Cobrado</th></tr></thead>
        <tbody>
          <tr v-for="s in mySales" :key="s.id">
            <td>{{ new Date(s.created_at).toLocaleString() }}</td>
            <td>{{ s.asset }}</td>
            <td>{{ s.quantity }}</td>
            <td>{{ s.buyer }}</td>
            <td>{{ s.amount.toFixed(2) }} {{ s.currency }}</td>
            <td>{{ s.fee_amount.toFixed(2) }}</td>
            <td><strong>{{ s.seller_amount.toFixed(2) }}</strong></td>
          </tr>
        </tbody>
      </table>
    </div>

    <template v-if="tab === 'market'">
      <div v-if="feedback" class="marketplace-feedback" :class="`marketplace-feedback--${feedback.type}`">
        {{ feedback.message }}
      </div>

      <div v-if="loading && !listings?.data.length" class="marketplace-state">
        <span class="marketplace-spinner" /><span>Cargando listings...</span>
      </div>

      <div v-else-if="error" class="marketplace-state marketplace-state--error">
        <i class="fas fa-exclamation-triangle" /> {{ error }}
      </div>

      <div v-else-if="listings?.data.length" class="marketplace-grid">
        <div v-for="listing in listings.data" :key="listing.id" class="marketplace-card">
          <div class="marketplace-card__rarity" :class="`rarity--${listing.asset.rarity.toLowerCase()}`">
            {{ listing.asset.rarity }}
          </div>
          <h3 class="marketplace-card__name">
            {{ listing.asset.name }}
          </h3>
          <p class="marketplace-card__category">
            {{ listing.asset.category }}
          </p>
          <p class="marketplace-card__seller">
            Vendido por {{ listing.seller_name }}
          </p>
          <p v-if="listing.quantity > 1" class="marketplace-card__quantity">
            Cantidad: {{ listing.quantity }}
          </p>
          <div class="marketplace-card__price">
            {{ listing.currency.symbol }}{{ listing.price.toFixed(2) }}
          </div>
          <button
            class="marketplace-card__buy"
            :disabled="buying === listing.id"
            @click="handleBuy(listing)"
          >
            <i class="fas fa-shopping-cart" /> {{ buying === listing.id ? 'Procesando...' : 'Comprar' }}
          </button>
        </div>
      </div>

      <div v-else class="marketplace-state marketplace-state--empty">
        <i class="fas fa-inbox" />
        <p>No hay activos publicados ahora mismo</p>
        <small>Vuelve a revisar en unos minutos</small>
      </div>
    </template>
  </div>
</template>

<style scoped>
.marketplace-page { max-width: 1100px; margin: 0 auto; padding: 1.5rem; }

.marketplace-header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  margin-bottom: 1.5rem;
  gap: 1rem;
  flex-wrap: wrap;
}

.marketplace-title { font-size: 1.5rem; font-weight: 700; margin: 0; display: flex; align-items: center; gap: 0.5rem; }
.marketplace-sub { color: #6b7280; margin: 0.25rem 0 0; }

.marketplace-refresh {
  display: flex; align-items: center; gap: 0.4rem;
  padding: 0.5rem 1rem; border-radius: 0.5rem; border: 1px solid #e5e7eb;
  background: #fff; cursor: pointer; font-size: 0.875rem;
}
.marketplace-refresh--spin i { animation: spin 1s linear infinite; }
@keyframes spin { to { transform: rotate(360deg); } }

.marketplace-feedback {
  padding: 0.75rem 1rem; border-radius: 0.5rem; margin-bottom: 1rem; font-size: 0.9rem;
}
.marketplace-feedback--success { background: #dcfce7; color: #166534; }
.marketplace-feedback--error { background: #fee2e2; color: #991b1b; }

.marketplace-state {
  display: flex; flex-direction: column; align-items: center; justify-content: center;
  gap: 0.5rem; padding: 3rem 1rem; color: #6b7280;
}
.marketplace-state--error { color: #dc2626; }
.marketplace-spinner {
  width: 24px; height: 24px; border: 3px solid #e5e7eb; border-top-color: #667eea;
  border-radius: 50%; animation: spin 0.8s linear infinite;
}

.marketplace-grid {
  display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 1rem;
}

.marketplace-card {
  border: 1px solid #e5e7eb; border-radius: 0.75rem; padding: 1rem;
  display: flex; flex-direction: column; gap: 0.35rem; background: #fff;
}

.marketplace-card__rarity {
  align-self: flex-start; font-size: 0.7rem; font-weight: 700; text-transform: uppercase;
  padding: 0.15rem 0.5rem; border-radius: 999px; background: #f3f4f6; color: #4b5563;
}
.rarity--rare { background: #dbeafe; color: #1e40af; }
.rarity--common { background: #f3f4f6; color: #4b5563; }

.marketplace-card__name { font-size: 1rem; font-weight: 600; margin: 0; }
.marketplace-card__category { font-size: 0.8rem; color: #9ca3af; margin: 0; text-transform: capitalize; }
.marketplace-card__seller { font-size: 0.8rem; color: #6b7280; margin: 0; }
.marketplace-card__quantity { font-size: 0.8rem; color: #6b7280; margin: 0; }

.marketplace-card__price { font-size: 1.25rem; font-weight: 700; color: #059669; margin-top: 0.25rem; }

.marketplace-card__buy {
  margin-top: 0.5rem; padding: 0.5rem; border-radius: 0.5rem; border: none;
  background: #667eea; color: #fff; font-weight: 600; cursor: pointer;
  display: flex; align-items: center; justify-content: center; gap: 0.4rem;
}
.marketplace-card__buy:disabled { opacity: 0.6; cursor: not-allowed; }

.marketplace-tabs { display: flex; gap: 0.5rem; margin-bottom: 1rem; }
.marketplace-tabs button {
  padding: 0.4rem 1rem; border-radius: 999px; border: 1px solid #e5e7eb; background: #fff; cursor: pointer; font-size: 0.875rem;
}
.marketplace-tabs button.active { background: #667eea; color: #fff; border-color: #667eea; }
.marketplace-table { width: 100%; border-collapse: collapse; font-size: 0.875rem; }
.marketplace-table th, .marketplace-table td { padding: 0.5rem; border-bottom: 1px solid #e5e7eb; text-align: left; }
.marketplace-link { background: none; border: none; color: #dc2626; cursor: pointer; }
</style>
