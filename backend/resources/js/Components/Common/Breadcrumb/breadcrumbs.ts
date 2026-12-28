/** Una miga de pan. Sin `route` es solo texto (la página actual o un grupo sin página propia). */
export interface BreadcrumbItem {
  label: string
  route?: string
  icon?: string
}

/** Raíz común a todas las migas: el panel de cada rol vive en /dashboard. */
export const HOME_CRUMB: BreadcrumbItem = { label: 'Dashboard', route: '/dashboard', icon: 'fas fa-home' }

/**
 * Arma las migas de una página: el inicio siempre va primero. El último elemento es la página actual (se pinta sin
 * enlace). Ejemplo: `crumbs('Trivia', { label: 'Salas', route: '/trivia-rooms' }, 'Sala ABC')`.
 */
export function crumbs(...items: Array<string | BreadcrumbItem>): BreadcrumbItem[] {
  return [HOME_CRUMB, ...items.map((item) => (typeof item === 'string' ? { label: item } : item))]
}
