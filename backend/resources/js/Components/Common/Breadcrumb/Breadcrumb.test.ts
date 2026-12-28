import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import Breadcrumb from './Breadcrumb.vue'
import { crumbs, HOME_CRUMB } from './breadcrumbs'

const LinkStub = { props: ['href'], template: '<a :href="href"><slot /></a>' }
const render = (items: ReturnType<typeof crumbs>) => mount(Breadcrumb, { props: { items }, global: { stubs: { Link: LinkStub } } })

describe('crumbs()', () => {
  it('antepone el inicio y acepta texto simple o migas completas', () => {
    expect(crumbs('Trivia', { label: 'Salas', route: '/trivia-rooms' }, 'Sala X')).toEqual([
      HOME_CRUMB, { label: 'Trivia' }, { label: 'Salas', route: '/trivia-rooms' }, { label: 'Sala X' }
    ])
  })
})

describe('Breadcrumb', () => {
  it('es una navegación con la página actual marcada y sin enlace', () => {
    const w = render(crumbs({ label: 'Salas', route: '/trivia-rooms' }, 'Sala X'))

    expect(w.find('nav').attributes('aria-label')).toBe('Migas de pan')
    const items = w.findAll('li')
    expect(items).toHaveLength(3)
    expect(items[2].attributes('aria-current')).toBe('page')
    expect(items[2].find('a').exists()).toBe(false)
    expect(items.slice(0, 2).every((li) => li.find('a').exists())).toBe(true)
    expect(w.findAll('a').map((a) => a.attributes('href'))).toEqual(['/dashboard', '/trivia-rooms'])
  })

  it('un grupo sin página propia (sin route) no es enlace aunque no sea el último', () => {
    const w = render(crumbs('Crecimiento', 'Retención'))

    expect(w.findAll('a')).toHaveLength(1) // solo el inicio
  })

  it('con más de 3 migas marca las intermedias como colapsables en móvil, dejando inicio y las dos últimas', () => {
    const w = render(crumbs('Bingo', 'Reportes', 'Ventas', 'Sala X'))
    const collapsed = w.findAll('li').map((li) => li.classes().includes('bc-collapsible'))

    expect(collapsed).toEqual([false, true, true, false, false])
    expect(w.findAll('li')[1].classes()).toContain('bc-ellipsis')
  })

  it('con 3 migas o menos no colapsa nada', () => {
    const w = render(crumbs('Premios'))

    expect(w.findAll('li').some((li) => li.classes().includes('bc-collapsible'))).toBe(false)
  })
})
