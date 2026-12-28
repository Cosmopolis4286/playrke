// @vitest-environment jsdom
import { describe, expect, it } from 'vitest'
import { sanitizeHtml } from './sanitizeHtml'

describe('sanitizeHtml', () => {
  it('deja el formato permitido', () => {
    expect(sanitizeHtml('<p>Hola <strong>mundo</strong><br><em>ok</em></p>')).toBe('<p>Hola <strong>mundo</strong><br><em>ok</em></p>')
  })

  it.each([
    ['tab dentro de javascript:', '<a href="java&#9;script:alert(1)">x</a>', 'script:'],
    ['xlink:href en svg', '<svg><a xlink:href="javascript:alert(1)"><text>x</text></a></svg>', 'javascript'],
    ['meta refresh', '<meta http-equiv="refresh" content="0;url=https://evil.example">', 'evil.example'],
    ['base href', '<base href="https://evil.example/">', 'evil.example'],
    ['overlay con style', '<div style="position:fixed;inset:0">Inicia sesión</div>', 'position'],
    ['formaction', '<button formaction="https://evil.example">x</button>', 'formaction'],
    ['onerror', '<img src=x onerror=alert(1)>', 'onerror'],
    ['script', '<script>alert(1)</script>hola', 'script'],
    ['iframe', '<iframe src="https://evil.example"></iframe>', 'iframe'],
    ['data: en enlace', '<a href="data:text/html;base64,PHNjcmlwdD4=">x</a>', 'data:']
  ])('neutraliza %s', (_name, html, forbidden) => {
    expect((sanitizeHtml(html) ?? '').toLowerCase()).not.toContain(forbidden)
  })

  it('los enlaces externos llevan noopener', () => {
    const out = sanitizeHtml('<a href="https://example.com" target="_blank">x</a>') ?? ''
    expect(out).toContain('noopener')
  })

  it('devuelve null si no queda nada', () => {
    expect(sanitizeHtml('<script>alert(1)</script>')).toBeNull()
  })
})
