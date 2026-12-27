<script setup lang="ts">
/** Centro de notificaciones: historial paginado, filtros y preferencias (silenciar tipos no críticos). */
import { onMounted, watch } from 'vue'
import { useNotificationCenter } from '@js/composables/notifications/useNotificationCenter'

const props = defineProps<{
  title?: string
  types: Record<string, string>
  mutableTypes: string[]
  mutedTypes: string[]
}>()

const { items, hasMore, unreadCount, loading, error, filters, muted, load, loadMore, markRead, markAllRead, remove, toggleMuted } =
  useNotificationCenter(props.mutedTypes)

// Solo rutas internas ("/algo"): el enlace viene del servidor, pero no se confía en él para navegar.
const safeUrl = (u?: string): string | null => (u && u.startsWith('/') && !u.startsWith('//') && !u.includes('\\') ? u : null)

watch(filters, () => load(true), { deep: true })
onMounted(() => load(true))
</script>

<template>
  <div class="container-fluid">
    <div class="d-flex align-items-center justify-content-between mb-3">
      <h4 class="mb-0">
        Notificaciones <span v-if="unreadCount > 0" class="badge bg-danger">{{ unreadCount }}</span>
      </h4>
      <button
        type="button"
        class="btn btn-sm btn-outline-secondary"
        :disabled="unreadCount === 0"
        @click="markAllRead"
      >
        Marcar todas como leídas
      </button>
    </div>

    <div class="row g-3">
      <div class="col-lg-8">
        <div class="d-flex gap-2 mb-2 align-items-center">
          <select v-model="filters.type" class="form-select form-select-sm w-auto" aria-label="Filtrar por tipo">
            <option value="">
              Todos los tipos
            </option>
            <option v-for="(label, code) in types" :key="code" :value="code">
              {{ label }}
            </option>
          </select>
          <div class="form-check mb-0">
            <input
              id="only-unread"
              v-model="filters.unread"
              type="checkbox"
              class="form-check-input"
            >
            <label for="only-unread" class="form-check-label small">Solo no leídas</label>
          </div>
        </div>

        <div v-if="error" class="alert alert-warning">
          {{ error }}
        </div>
        <ul class="list-group">
          <li
            v-for="n in items"
            :key="n.id"
            class="list-group-item d-flex align-items-start gap-2"
            :class="{ 'bg-light': n.is_read }"
          >
            <span class="fs-5">{{ n.type_icon }}</span>
            <div class="flex-grow-1">
              <div :class="n.is_read ? 'text-muted' : 'fw-semibold'">
                {{ n.title }}
              </div>
              <div class="small">
                {{ n.message }}
              </div>
              <div class="small text-muted">
                {{ n.formatted_time }}
                <a
                  v-if="safeUrl(n.data?.url)"
                  :href="safeUrl(n.data?.url) ?? '#'"
                  class="ms-2"
                  @click="markRead(n)"
                >Abrir</a>
              </div>
            </div>
            <button
              v-if="!n.is_read"
              type="button"
              class="btn btn-xs btn-outline-primary"
              title="Marcar como leída"
              @click="markRead(n)"
            >
              <i class="fas fa-check" />
            </button>
            <button
              type="button"
              class="btn btn-xs btn-outline-danger"
              title="Eliminar"
              @click="remove(n)"
            >
              <i class="fas fa-trash" />
            </button>
          </li>
          <li v-if="!loading && items.length === 0" class="list-group-item text-muted text-center">
            No hay notificaciones.
          </li>
        </ul>
        <div class="text-center mt-2">
          <button
            v-if="hasMore"
            type="button"
            class="btn btn-sm btn-outline-primary"
            :disabled="loading"
            @click="loadMore"
          >
            {{ loading ? 'Cargando…' : 'Ver más' }}
          </button>
        </div>
      </div>

      <div class="col-lg-4">
        <div class="card">
          <div class="card-header">
            Preferencias
          </div>
          <div class="card-body">
            <p class="small text-muted">
              Silencia los avisos que no te interesan. Los de dinero, sistema e inscripciones siempre te llegan.
            </p>
            <div v-for="t in mutableTypes" :key="t" class="form-check form-switch">
              <input
                :id="`mute-${t}`"
                class="form-check-input"
                type="checkbox"
                :checked="!muted.includes(t)"
                @change="toggleMuted(t)"
              >
              <label :for="`mute-${t}`" class="form-check-label">{{ types[t] ?? t }}</label>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>
