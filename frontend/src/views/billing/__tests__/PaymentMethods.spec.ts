import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { createPinia, setActivePinia } from 'pinia'
import { TooltipProvider } from 'reka-ui'
import { defineComponent, h, type Component } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'

import NotReadyAlert from '@/components/billing/NotReadyAlert.vue'
import StaffSessionBanner from '@/components/shell/StaffSessionBanner.vue'
import { useAuth } from '@/stores/auth'

import PaymentMethodsView from '../PaymentMethodsView.vue'

const card = { id: 'pm1', type: 'card', brand: 'Visa', last4: '4242', expiry_month: 4, expiry_year: 2029, mandate: null, is_default: true, added_at: '2026-12-01T10:00:00Z' }
const upi = { id: 'pm2', type: 'upi_autopay', brand: null, last4: null, expiry_month: null, expiry_year: null,
  mandate: { max_amount: { amount: '15000.00', currency: 'INR' }, expires_at: null }, is_default: false, added_at: '2026-12-02T10:00:00Z' }

async function render(view: Component, data: [unknown[], unknown][], props: Record<string, unknown> = {}, user: Record<string, unknown> = {}) {
  const errors: unknown[] = []
  vi.stubGlobal('localStorage', { getItem: () => null, setItem: () => {}, removeItem: () => {} })
  const pinia = createPinia()
  setActivePinia(pinia)
  ;(useAuth() as unknown as { user: unknown }).user = { id: 'u1', name: 'Asha', permissions: [], organization_count: 1,
    current_organization: { id: 'o1', name: 'Globex', role: 'owner', permissions: ['billing.view', 'billing.manage'] }, ...user }
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false, enabled: false } } })
  for (const [key, value] of data) queryClient.setQueryData(key, value)
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:p(.*)*', name: 'any', component: { template: '<div />' } },
    { path: '/onboarding', name: 'onboarding', component: { template: '<div />' } }, { path: '/add-funds', name: 'add-funds', component: { template: '<div />' } }] })
  await router.push('/billing/payment-methods')
  const wrapper = mount(defineComponent({ render: () => h(TooltipProvider, () => h(view, props)) }), {
    global: { plugins: [pinia, router, [VueQueryPlugin, { queryClient }]], config: { errorHandler: (e: unknown) => { errors.push(e) } } },
  })
  await flushPromises()
  return { wrapper, errors }
}

describe('Payment methods and billing warnings', () => {
  it('lists methods as cards with a white UPI button, a default badge and a red remove icon', async () => {
    const { wrapper, errors } = await render(PaymentMethodsView, [[['payment-methods', 'o1'], [card, upi]]])
    expect(errors).toEqual([])
    const text = wrapper.text()
    expect(text).toContain('Visa •••• 4242')
    expect(text).toContain('Expires 04/29')
    expect(text).toContain('Up to ₹15,000.00 a payment')
    expect(text).toContain('Default')
    const addUpi = wrapper.findAll('button').find((b) => b.text().includes('Add UPI AutoPay'))!
    expect(addUpi.classes()).toContain('bg-card')
    expect(wrapper.find('[aria-label="Remove UPI AutoPay"]').exists()).toBe(true)
    expect(wrapper.findAll('button').filter((b) => b.text() === 'Make default')).toHaveLength(1)
  })

  it('warns a pay-later customer with no saved method', async () => {
    const { wrapper, errors } = await render(PaymentMethodsView, [[['payment-methods', 'o1'], []], [['billing-balance', 'o1'], { payment_model: 'postpaid' }]])
    expect(errors).toEqual([])
    expect(wrapper.find('[role="note"]').text()).toContain('You pay later')
    expect(wrapper.text()).toContain('Add your first card')
  })

  it('shows "finish setting up billing" and the staff session as warnings', async () => {
    const notReady = await render(NotReadyAlert, [], { state: { onboarded: false, readiness_reason: null }, what: 'volumes' })
    expect(notReady.wrapper.find('[role="note"]').text()).toContain('Finish setting up billing before creating volumes.')
    const staff = await render(StaffSessionBanner, [], {}, { impersonated_by: { name: 'Ravi' } })
    expect(staff.wrapper.find('[role="status"]').classes()).toContain('bg-warning')
  })
})
