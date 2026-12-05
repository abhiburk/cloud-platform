import { AxiosError } from 'axios'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'

import { api } from '@/lib/api'
import { useSite } from '@/stores/site'

import ForgotPasswordView from '../ForgotPasswordView.vue'
import SignInView from '../SignInView.vue'
import SignUpView from '../SignUpView.vue'

// A stand-in for Cloudflare Turnstile's script: it "loads" at once and calls back with a token when rendered.
function fakeTurnstile(): { rendered: number } {
  const state = { rendered: 0 }
  ;(window as unknown as { turnstile: unknown }).turnstile = {
    render: (_el: HTMLElement, options: { callback: (t: string) => void }) => { state.rendered++; options.callback('token-1'); return 'w1' },
    reset: () => undefined,
    remove: () => undefined,
  }
  const append = document.head.appendChild.bind(document.head)
  vi.spyOn(document.head, 'appendChild').mockImplementation(<T extends Node>(node: T): T => {
    const result = append(node)
    if (node instanceof HTMLScriptElement) queueMicrotask(() => node.dispatchEvent(new Event('load')))
    return result
  })
  return state
}

function setup(component: object) {
  const errors: unknown[] = []
  const pinia = createPinia()
  setActivePinia(pinia)
  useSite().captcha = { provider: 'turnstile', site_key: '0x4AAA-site', sign_in_after: 3 }
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:p(.*)*', name: 'sign-in', component: { template: '<div />' } },
    { path: '/forgot', name: 'forgot-password', component: { template: '<div />' } }, { path: '/up', name: 'sign-up', component: { template: '<div />' } },
    { path: '/2fa', name: 'two-factor', component: { template: '<div />' } }] })
  const wrapper = mount(defineComponent({ render: () => h(component) }), { global: { plugins: [pinia, router], config: { errorHandler: (e: unknown) => { errors.push(e) } } } })
  return { wrapper, errors }
}

afterEach(() => vi.restoreAllMocks())

describe('the robot check on the sign-in screens', () => {
  it('appears on sign-in only once the server asks for it, then sends its token', async () => {
    const turnstile = fakeTurnstile()
    const post = vi.spyOn(api, 'post').mockRejectedValueOnce(new AxiosError('422', '422', undefined, undefined,
      { status: 422, data: { message: 'x', errors: { captcha: ['Please confirm you are not a robot.'] } } } as never))
      .mockResolvedValue({ data: { two_factor: false } })
    vi.spyOn(api, 'get').mockResolvedValue({ data: { data: null } })
    const { wrapper, errors } = setup(SignInView)
    await flushPromises()
    expect(wrapper.find('[data-testid="captcha"]').exists()).toBe(false)

    await wrapper.find('input[type="email"]').setValue('asha@globex.in')
    await wrapper.find('form').trigger('submit')
    await flushPromises()
    expect(wrapper.text()).toContain('Please confirm you are not a robot.')
    expect(wrapper.find('[data-testid="captcha"]').exists()).toBe(true)
    expect(turnstile.rendered).toBe(1)

    await wrapper.find('form').trigger('submit')
    await flushPromises()
    const login = post.mock.calls.filter((c) => c[0] === '/auth/login')
    expect(login[login.length - 1]?.[1]).toMatchObject({ email: 'asha@globex.in', captcha_token: 'token-1' })
    expect(errors).toEqual([])
  })

  it('is on the forgot-password screen from the start', async () => {
    fakeTurnstile()
    const post = vi.spyOn(api, 'post').mockResolvedValue({ data: {} })
    vi.spyOn(api, 'get').mockResolvedValue({ data: {} })
    const { wrapper, errors } = setup(ForgotPasswordView)
    await flushPromises()
    expect(wrapper.find('[data-testid="captcha"]').exists()).toBe(true)
    await wrapper.find('input[type="email"]').setValue('asha@globex.in')
    await wrapper.find('form').trigger('submit')
    await flushPromises()
    expect(post.mock.calls.find((c) => c[0] === '/auth/forgot-password')?.[1]).toEqual({ email: 'asha@globex.in', captcha_token: 'token-1' })
    expect(errors).toEqual([])
  })

  it('is on the sign-up screen, labelled', async () => {
    fakeTurnstile()
    vi.spyOn(api, 'get').mockResolvedValue({ data: {} })
    const { wrapper, errors } = setup(SignUpView)
    await flushPromises()
    expect(errors).toEqual([])
    expect(wrapper.text()).toContain('Robot check')
    expect(wrapper.find('[data-testid="captcha"]').exists()).toBe(true)
  })
})
