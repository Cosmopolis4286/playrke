<script setup lang="ts">
import { ref, computed, watch, nextTick } from 'vue'
import { usePage } from '@inertiajs/vue3'
import GuestLayout from '@js/Layouts/GuestLayout.vue'
import { Link } from '@inertiajs/vue3'
import { useLogin } from '@js/composables/auth/useLogin'
import { useTurnstile } from '@js/composables/common/useTurnstile'
import AuthFormField from '@js/Components/auth/AuthFormField.vue'
import DemoCredentials from '@js/Components/auth/DemoCredentials.vue'
import LoadingOverlay from '@js/Components/games/Trivia/Shared/LoadingOverlay.vue'

defineProps<{ register: Boolean }>()

const { form, loading, isBusy, requiresTurnstile, submit, markTouched, fieldError, twoFactorRequired, twoFactorCode, submitTwoFactor } = useLogin()
const { siteKey, token: turnstileToken, render: renderTurnstile, reset: resetTurnstile } = useTurnstile()

const page = usePage<{ app?: { env?: string } }>()
const isDev = computed(() => ['local', 'testing'].includes(page.props.app?.env ?? ''))

const turnstileContainer = ref<HTMLElement | null>(null)

watch(requiresTurnstile, async (needed) => {
  if (needed) {
    await nextTick()
    if (turnstileContainer.value) renderTurnstile(turnstileContainer.value)
  }
})

const onSubmit = () => submit(turnstileToken.value || undefined).finally(() => {
  if (requiresTurnstile.value) resetTurnstile()
})

const fillFromDemo = ({ login, password }: { login: string; password: string }) => {
  form.login    = login
  form.password = password
}
</script>

<template>
  <GuestLayout title="Iniciar sesión" show-stats tagline-icon="fa-lock">
    <template #tagline>
      Bienvenido de vuelta
    </template>

    <template #form-content>
      <!-- Segundo paso (2FA): código de la app autenticadora o un código de recuperación -->
      <form v-if="twoFactorRequired" novalidate @submit.prevent="submitTwoFactor">
        <p class="auth-form__helper">
          Introduce el código de 6 dígitos de tu app de autenticación, o un código de recuperación.
        </p>
        <input
          v-model="twoFactorCode"
          class="auth-form__input"
          type="text"
          inputmode="text"
          autocomplete="one-time-code"
          maxlength="32"
          placeholder="Código"
          :disabled="isBusy"
          autofocus
        >
        <button type="submit" class="auth-form__submit" :disabled="isBusy || !twoFactorCode.trim()">
          <span class="auth-form__submit-text">Verificar</span>
          <span v-if="loading" class="spinner-border spinner-border-sm" aria-hidden="true" />
        </button>
      </form>

      <form v-else novalidate @submit.prevent="onSubmit">
        <AuthFormField
          v-model="form.login"
          icon="fa-user"
          placeholder="Email o Usuario"
          maxlength="40"
          required
          :disabled="isBusy"
          :error="fieldError('login')"
          @input="markTouched('login')"
        />

        <AuthFormField
          v-model="form.password"
          type="password"
          icon="fa-lock"
          placeholder="Contraseña"
          required
          :disabled="isBusy"
          :error="fieldError('password')"
          @input="markTouched('password')"
        />

        <div class="auth-form__checkbox">
          <input
            id="remember"
            v-model="form.remember"
            type="checkbox"
            :disabled="isBusy"
          >
          <label for="remember" class="auth-form__checkbox-text">Recordarme</label>
        </div>

        <div v-if="requiresTurnstile && siteKey" ref="turnstileContainer" class="auth-form__turnstile" />

        <button type="submit" class="auth-form__submit" :disabled="isBusy || (requiresTurnstile && !turnstileToken)">
          <span class="auth-form__submit-text">Iniciar Sesión</span>
          <span v-if="loading" class="spinner-border spinner-border-sm" aria-hidden="true" />
        </button>

        <p class="auth-form__helper">
          <Link href="/forgot-password">
            ¿Olvidaste tu contraseña?
          </Link>
        </p>
      </form>
    </template>

    <template v-if="register" #footer-content>
      <Link href="/register" class="auth-footer__link">
        <span>¿No tienes una cuenta?</span>
        <strong>Crear una</strong>
      </Link>
    </template>
  </GuestLayout>

  <DemoCredentials v-if="isDev" @fill-credentials="fillFromDemo" />

  <Teleport to="body">
    <LoadingOverlay v-if="loading" message="Iniciando sesión..." />
  </Teleport>
</template>
