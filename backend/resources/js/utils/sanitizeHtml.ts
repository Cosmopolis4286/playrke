import DOMPurify from 'dompurify'

/**
 * Etiquetas y atributos permitidos para HTML editado por administradores
 * (reglamento del Bingo, títulos de la portada). Lista cerrada: todo lo que
 * no esté aquí se elimina, incluidos meta/base/svg/form/style y cualquier
 * atributo `style`, `on*` o `formaction`.
 */
const ALLOWED_TAGS = [
  'p', 'br', 'hr', 'span', 'div', 'strong', 'b', 'em', 'i', 'u', 's', 'small', 'sub', 'sup',
  'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'blockquote', 'a', 'table', 'thead',
  'tbody', 'tr', 'th', 'td'
]
const ALLOWED_ATTR = ['href', 'title', 'target', 'rel', 'colspan', 'rowspan']

let hooked = false

function ensureHooks(): void {
  if (hooked) return
  hooked = true
  // Enlaces externos: nunca con acceso a window.opener.
  DOMPurify.addHook('afterSanitizeAttributes', (node) => {
    if (node.tagName === 'A') {
      node.setAttribute('rel', 'noopener noreferrer nofollow')
      if (node.getAttribute('target')) node.setAttribute('target', '_blank')
    }
  })
}

/**
 * Sanitiza HTML con DOMPurify y una lista cerrada de etiquetas.
 * Solo se permiten enlaces http(s), mailto y tel.
 */
export function sanitizeHtml(html: string): string | null {
  ensureHooks()
  const clean = DOMPurify.sanitize(html, {
    ALLOWED_TAGS,
    ALLOWED_ATTR,
    ALLOWED_URI_REGEXP: /^(?:https?|mailto|tel):/i,
    ALLOW_DATA_ATTR: false,
    ALLOW_ARIA_ATTR: false
  })
  return clean || null
}
