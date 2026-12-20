import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

const post = vi.fn()
vi.mock('@/js/plugins/axios', () => ({ default: { post: (...a: unknown[]) => post(...a) } }))

import ExternalClaimVerification from './ExternalClaimVerification.vue'

const mountIt = () => mount(ExternalClaimVerification, {
  props: { apiBase: '/bingo/external/abc', phoneMasked: '+584•••••••••' },
})

describe('ExternalClaimVerification', () => {
  beforeEach(() => { post.mockReset() })

  it('muestra el teléfono enmascarado y deshabilita el botón hasta tener 4 dígitos', async () => {
    const w = mountIt()
    expect(w.text()).toContain('+584•••••••••')
    expect(w.get('button').attributes('disabled')).toBeDefined()

    await w.get('input').setValue('45')
    expect(w.get('button').attributes('disabled')).toBeDefined()

    await w.get('input').setValue('4567')
    expect(w.get('button').attributes('disabled')).toBeUndefined()
  })

  it('solo admite dígitos y máximo 4', async () => {
    const w = mountIt()
    await w.get('input').setValue('a1b2c3d4e5')
    expect((w.get('input').element as HTMLInputElement).value).toBe('1234')
  })

  it('envía los dígitos y emite verified al confirmar', async () => {
    post.mockResolvedValue({ data: { success: true } })
    const w = mountIt()
    await w.get('input').setValue('4567')
    await w.get('form').trigger('submit')
    await flushPromises()

    expect(post).toHaveBeenCalledWith('/bingo/external/abc/verify-claim', { phone_last4: '4567' })
    expect(w.emitted('verified')).toHaveLength(1)
  })

  it('muestra el mensaje del servidor si no coincide y no emite verified', async () => {
    post.mockImplementation(() => Promise.reject({ response: { data: { message: 'Los dígitos no coinciden.' } } }))
    const w = mountIt()
    await w.get('input').setValue('0000')
    await w.get('form').trigger('submit')
    await flushPromises()

    expect(w.get('[role="alert"]').text()).toBe('Los dígitos no coinciden.')
    expect(w.emitted('verified')).toBeUndefined()
  })
})
