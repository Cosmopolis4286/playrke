<script setup lang="ts">
import { computed } from 'vue'
import { router } from '@inertiajs/vue3'
import { getRoute } from '@js/routes/triviaRoutes'
import { showToast } from '@js/utils/toast'
import { formatAccessCode, inviteMessage, telegramShareUrl, whatsappShareUrl } from '../Room/roomInvite'

/** Invitación a una sala privada: enlace y código para compartir, y renovación del código. */
const props = defineProps<{
  roomId: string
  roomTitle: string
  invite: { code: string; url: string }
  /** Solo una sala en espera puede cambiar de código. */
  canRegenerate: boolean
}>()

const message = computed(() => inviteMessage(props.roomTitle, props.invite.url))
const whatsappUrl = computed(() => whatsappShareUrl(message.value))
const telegramUrl = computed(() => telegramShareUrl(props.invite.url, message.value))

async function copy(text: string, label: string): Promise<void> {
  try {
    await navigator.clipboard.writeText(text)
    showToast(`${label} copiado.`, 'success')
  } catch {
    showToast('No se pudo copiar. Selecciona el texto y cópialo a mano.', 'error')
  }
}

function regenerate(): void {
  const confirmed = window.confirm(
    'Se emitirá un código nuevo y el enlace actual dejará de funcionar para quien aún no entró. '
      + 'Quienes ya están dentro siguen en la sala. ¿Continuar?'
  )

  if (confirmed) {
    router.post(getRoute('roomsRegenerateCode', { id: props.roomId }), {}, { preserveScroll: true })
  }
}
</script>

<template>
  <section class="ip-card rounded-lg p-5 shadow-sm" aria-labelledby="room-invite-title">
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
      <h2 id="room-invite-title" class="ip-text text-base font-bold">
        🔒 Sala privada: invita a tus jugadores
      </h2>
      <span class="ip-muted text-xs">No aparece en el lobby; solo entra quien tenga el enlace o el código.</span>
    </div>

    <div class="grid gap-3 md:grid-cols-[1fr_auto]">
      <div class="flex min-w-0 gap-2">
        <input
          :value="invite.url"
          readonly
          aria-label="Enlace de invitación"
          class="ip-input min-w-0 flex-1 rounded-md px-3 py-2 text-sm"
          @focus="($event.target as HTMLInputElement).select()"
        >
        <button type="button" class="ip-btn rounded-md px-3 py-2 text-sm font-semibold" @click="copy(invite.url, 'Enlace')">
          Copiar enlace
        </button>
      </div>

      <div class="flex gap-2">
        <span class="ip-code rounded-md px-3 py-2 font-mono text-sm font-bold tracking-widest" aria-label="Código de acceso">
          {{ formatAccessCode(invite.code) }}
        </span>
        <button type="button" class="ip-btn rounded-md px-3 py-2 text-sm font-semibold" @click="copy(invite.code, 'Código')">
          Copiar código
        </button>
      </div>
    </div>

    <div class="mt-3 flex flex-wrap gap-2">
      <a
        :href="whatsappUrl"
        target="_blank"
        rel="noopener noreferrer"
        class="ip-share rounded-md bg-emerald-600 px-3 py-2 text-sm font-semibold text-white hover:bg-emerald-700"
      >
        Compartir por WhatsApp
      </a>
      <a
        :href="telegramUrl"
        target="_blank"
        rel="noopener noreferrer"
        class="ip-share rounded-md bg-sky-600 px-3 py-2 text-sm font-semibold text-white hover:bg-sky-700"
      >
        Compartir por Telegram
      </a>
      <button
        v-if="canRegenerate"
        type="button"
        class="ip-btn ml-auto rounded-md px-3 py-2 text-sm font-semibold"
        @click="regenerate"
      >
        Emitir código nuevo
      </button>
    </div>
  </section>
</template>

<style scoped>
.ip-card { background: var(--ds-surface); border: 1px solid var(--ds-border); }
.ip-text { color: var(--ds-text); }
.ip-muted { color: var(--ds-text-muted); }
.ip-input { background: var(--ds-surface-2); border: 1px solid var(--ds-border-2); color: var(--ds-text); }
.ip-code { background: var(--ds-surface-2); border: 1px solid var(--ds-border-2); color: var(--ds-text); }
.ip-btn { background: var(--ds-surface-2); border: 1px solid var(--ds-border-2); color: var(--ds-text); }
.ip-btn:hover { filter: brightness(1.15); }
.ip-share { display: inline-block; }
</style>
