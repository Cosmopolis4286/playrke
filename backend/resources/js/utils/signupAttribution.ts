/**
 * Atribución de registro (primer contacto): guarda utm_* y el dominio de referencia la
 * primera vez que alguien llega, y los entrega al registrarse. Solo el dominio del
 * referrer (nunca la ruta ni parámetros).
 */
export interface SignupAttribution {
  source?: string
  medium?: string
  campaign?: string
  referrer?: string
}

const KEY = 'signup_attribution'

export function captureAttribution(search = window.location.search, referrer = document.referrer): void {
  try {
    if (sessionStorage.getItem(KEY)) return
    const params = new URLSearchParams(search)
    const data: SignupAttribution = {}
    const source = params.get('utm_source')
    const medium = params.get('utm_medium')
    const campaign = params.get('utm_campaign')
    if (source) data.source = source.slice(0, 120)
    if (medium) data.medium = medium.slice(0, 120)
    if (campaign) data.campaign = campaign.slice(0, 160)
    if (referrer) {
      try {
        const host = new URL(referrer).host
        if (host && host !== window.location.host) data.referrer = host
      } catch {
        // referrer inválido: se ignora
      }
    }
    if (Object.keys(data).length) sessionStorage.setItem(KEY, JSON.stringify(data))
  } catch {
    // sin sessionStorage (modo privado): no hay atribución, el registro sigue igual
  }
}

export function getAttribution(): SignupAttribution | undefined {
  try {
    const raw = sessionStorage.getItem(KEY)

    return raw ? (JSON.parse(raw) as SignupAttribution) : undefined
  } catch {
    return undefined
  }
}
