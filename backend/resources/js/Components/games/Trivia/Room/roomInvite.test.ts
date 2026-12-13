import { describe, expect, it } from 'vitest'
import { formatAccessCode, inviteMessage, telegramShareUrl, whatsappShareUrl } from './roomInvite'

describe('formatAccessCode', () => {
  it('agrupa de a cuatro y pasa a mayúsculas', () => {
    expect(formatAccessCode('k7m39qxa')).toBe('K7M3-9QXA')
  })

  it('ignora espacios y guiones al volver a formatear', () => {
    expect(formatAccessCode('K7M3-9QXA')).toBe('K7M3-9QXA')
    expect(formatAccessCode(' k7m3 9qxa ')).toBe('K7M3-9QXA')
  })

  it('no deja un guion colgando en códigos cortos o múltiplos de cuatro', () => {
    expect(formatAccessCode('ABC')).toBe('ABC')
    expect(formatAccessCode('ABCD')).toBe('ABCD')
    expect(formatAccessCode('ABCDEF')).toBe('ABCD-EF')
  })
})

describe('invitación', () => {
  const url = 'https://playrke.test/trivia/room/K7M39QXA/lobby'

  it('arma un mensaje con el título y el enlace', () => {
    expect(inviteMessage('Cine', url)).toContain('«Cine»')
    expect(inviteMessage('Cine', url)).toContain(url)
  })

  it('codifica el mensaje para WhatsApp', () => {
    const link = whatsappShareUrl('Hola & chao ¿vienes?')
    expect(link.startsWith('https://wa.me/?text=')).toBe(true)
    expect(link).not.toContain(' ')
    expect(decodeURIComponent(link.split('text=')[1])).toBe('Hola & chao ¿vienes?')
  })

  it('codifica enlace y mensaje por separado para Telegram', () => {
    const link = telegramShareUrl(url, 'Ven a jugar')
    expect(link.startsWith('https://t.me/share/url?url=')).toBe(true)
    const params = new URL(link).searchParams
    expect(params.get('url')).toBe(url)
    expect(params.get('text')).toBe('Ven a jugar')
  })
})
