import { describe, expect, it } from 'vitest'
import { stopText } from './stopText'

describe('stopText', () => {
  it('traduce según el idioma de la interfaz', () => {
    expect(stopText('es')('play.stopBtn')).toBe('¡STOP!')
    expect(stopText('en')('play.stopBtn')).toBe('STOP!')
  })

  it('interpola parámetros y deja el marcador si falta alguno', () => {
    expect(stopText('en')('play.round', { n: 3 })).toBe('Round 3')
    expect(stopText('es')('lobby.meta', { host: 'Ana', players: 2, max: 20, rounds: 5, seconds: 60 })).toBe('Ana · 2/20 jugadores · 5 rondas · 60 s')
    expect(stopText('es')('play.round', {})).toBe('Ronda {n}')
  })

  it('un idioma desconocido cae al español y una clave desconocida devuelve la clave', () => {
    expect(stopText('fr')('play.loading')).toBe('Cargando…')
    expect(stopText('en')('no.existe')).toBe('no.existe')
  })

  it('español e inglés tienen exactamente las mismas claves y los mismos parámetros', async () => {
    const mod = await import('./stopText')
    // Se leen las claves probando ambos diccionarios con el traductor y una lista conocida vía el módulo fuente.
    const source = await import('./stopText?raw').then((m) => m.default as string)
    const blocks = source.split('const en: Dict')
    const keys = (block: string) => [...block.matchAll(/'([a-z]+(?:\.[A-Za-z_]+)+|home)':/g)].map((m) => m[1]).sort()
    expect(keys(blocks[0]).length).toBeGreaterThan(40)
    expect(keys(blocks[1].split('const DICTS')[0])).toEqual(keys(blocks[0]))

    const params = (text: string) => [...text.matchAll(/\{(\w+)\}/g)].map((m) => m[1]).sort()
    for (const key of keys(blocks[0])) {
      expect(params(mod.stopText('en')(key)), key).toEqual(params(mod.stopText('es')(key)))
    }
  })
})
