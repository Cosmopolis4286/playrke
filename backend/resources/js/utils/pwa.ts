/**
 * Registra el service worker (app instalable, estáticos en caché y avisos push). Solo en producción y con HTTPS (o localhost):
 * en desarrollo un service worker con caché estorba al recargar. Idempotente: varias páginas pueden llamarlo.
 */
export function registerServiceWorker(): void {
  if (!import.meta.env.PROD || typeof navigator === 'undefined' || !('serviceWorker' in navigator)) return
  const w = window as unknown as { _swRegistration?: boolean }
  if (w._swRegistration) return
  w._swRegistration = true

  const register = () => { void navigator.serviceWorker.register('/sw.js').catch(() => undefined) }
  if (document.readyState === 'complete') register()
  else window.addEventListener('load', register, { once: true })
}
