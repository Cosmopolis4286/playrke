<script setup lang="ts">
import { ref } from 'vue'
import { useToast } from 'vue-toastification'
import { useSellerLinkRenewal, type LinkRenewalSeller } from '@/js/composables/roles/admin/external-player/useSellerLinkRenewal'

/**
 * Qué vendedores pueden regenerar el enlace de SUS compradores externos.
 * Regenerar invalida el enlace anterior, por eso no viene con el rol: lo
 * concede el admin o quien está por encima del vendedor en la jerarquía.
 */
const toast = useToast()
const { sellers, loading, savingId, load, setEnabled } = useSellerLinkRenewal()

const open = ref(false)
const search = ref('')
const days = ref<number | null>(30)

async function toggle(seller: LinkRenewalSeller) {
  try {
    await setEnabled(seller, !seller.enabled, days.value)
    toast.success(seller.enabled ? 'Permiso revocado' : 'Permiso concedido')
  } catch (error: any) {
    toast.error(error?.response?.data?.message ?? 'No se pudo actualizar el permiso')
  }
}

function expiryLabel(seller: LinkRenewalSeller): string {
  if (!seller.enabled) return ''
  if (seller.via_role) return 'Por su rol'
  return seller.expires_at ? `Hasta ${new Date(seller.expires_at).toLocaleDateString()}` : 'Sin vencimiento'
}

async function onOpen() {
  open.value = !open.value
  if (open.value && sellers.value.length === 0) await load()
}

</script>

<template>
  <div class="card card-outline card-info slr">
    <div class="card-header" role="button" @click="onOpen">
      <h3 class="card-title">
        <i class="fas fa-link mr-2" aria-hidden="true" />
        Renovación de enlaces por vendedor
      </h3>
      <div class="card-tools">
        <i :class="open ? 'fas fa-chevron-up' : 'fas fa-chevron-down'" aria-hidden="true" />
      </div>
    </div>

    <div v-if="open" class="card-body">
      <p class="text-muted mb-3">
        Elige qué vendedores pueden regenerar el enlace de <strong>sus propios</strong> compradores
        (el enlace anterior deja de funcionar). Bloquear o reactivar jugadores no se delega.
      </p>

      <div class="slr__filters">
        <input
          v-model="search"
          type="search"
          class="form-control form-control-sm"
          placeholder="Buscar vendedor…"
          aria-label="Buscar vendedor"
          @keyup.enter="load(search)"
        >
        <label class="slr__days">
          Vigencia al conceder
          <select v-model="days" class="form-control form-control-sm">
            <option :value="7">7 días</option>
            <option :value="30">30 días</option>
            <option :value="90">90 días</option>
            <option :value="null">Sin vencimiento</option>
          </select>
        </label>
      </div>

      <p v-if="loading" class="text-muted mb-0">Cargando…</p>
      <p v-else-if="sellers.length === 0" class="text-muted mb-0">No hay vendedores en tu red.</p>

      <ul v-else class="slr__list">
        <li v-for="seller in sellers" :key="seller.user_id" class="slr__row">
          <div class="slr__who">
            <strong>{{ seller.name }}</strong>
            <small class="text-muted">{{ seller.email }}</small>
          </div>
          <small class="slr__state">{{ expiryLabel(seller) }}</small>
          <button
            type="button"
            class="btn btn-sm"
            :class="seller.enabled ? 'btn-outline-danger' : 'btn-outline-primary'"
            :disabled="savingId === seller.user_id || seller.via_role"
            :title="seller.via_role ? 'Heredado del rol: se cambia en la matriz de permisos' : ''"
            @click="toggle(seller)"
          >
            {{ seller.enabled ? 'Quitar' : 'Permitir' }}
          </button>
        </li>
      </ul>
    </div>
  </div>
</template>

<style scoped>
.slr { margin-bottom: 1rem; }
.slr .card-header { cursor: pointer; }
.slr__filters { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end; margin-bottom: 12px; }
.slr__filters input { max-width: 280px; }
.slr__days { display: flex; flex-direction: column; font-size: 0.8rem; margin: 0; }
.slr__list { list-style: none; margin: 0; padding: 0; }
.slr__row { display: flex; align-items: center; gap: 12px; padding: 8px 0; border-top: 1px solid rgba(128, 128, 128, 0.2); }
.slr__who { display: flex; flex-direction: column; flex: 1; min-width: 0; }
.slr__state { min-width: 8rem; text-align: right; }
</style>
