/** Código de acceso agrupado de a cuatro para leerlo o dictarlo: "K7M39QXA" → "K7M3-9QXA". */
export function formatAccessCode(code: string): string {
  return code.replace(/[^A-Za-z0-9]/g, '').toUpperCase().replace(/(.{4})(?=.)/g, '$1-')
}

/** Mensaje que se envía con la invitación a una sala. */
export function inviteMessage(title: string, url: string): string {
  return `Te invito a jugar «${title}» en El Poder del Saber: ${url}`
}

export function whatsappShareUrl(message: string): string {
  return `https://wa.me/?text=${encodeURIComponent(message)}`
}

export function telegramShareUrl(url: string, message: string): string {
  return `https://t.me/share/url?url=${encodeURIComponent(url)}&text=${encodeURIComponent(message)}`
}
