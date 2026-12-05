import { describe, expect, it } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { createPinia, setActivePinia } from 'pinia'
import { TooltipProvider } from 'reka-ui'
import { defineComponent, h } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'

import { useAuth } from '@/stores/auth'

import CreateNetworkView from '../CreateNetworkView.vue'

// A free network type (staff made it free): no prices, no billing options, "Free" instead (CloudBill ADR-0064 step 6).
const catalog = {
  billing_cycles: [{ code: 'hourly', label: 'Hourly', unit: 'hour', months: 0, payable_monthly: false }],
  regions: [{ id: 'r1', code: 'in-mum-1', name: 'Mumbai', location: 'Mumbai', country_code: 'IN', icon_url: null }],
  images: [], sizes: [], storage_classes: [], disk: null,
  network_offerings: [{ id: 'n1', code: 'isolated-standard', name: 'Standard network', description: null, kind: 'isolated', free: true, services: ['Dhcp'], egress_default_allow: true,
    prices: { hourly: null }, paid_monthly: null, region_ids: ['r1'] }],
}

describe('CreateNetworkView', () => {
  it('shows a free network type as free, without billing options', async () => {
    const errors: unknown[] = []
    const pinia = createPinia()
    setActivePinia(pinia)
    const auth = useAuth()
    ;(auth as unknown as { user: unknown }).user = { id: 'u1', permissions: [], current_organization: { id: 'o1', name: 'Globex', role: 'owner', permissions: [] }, organization_count: 1 }
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false, enabled: false } } })
    queryClient.setQueryData(['catalog', 'o1'], catalog)
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:p(.*)*', component: { template: '<div />' } }] })
    // The app shell provides tooltips.
    const wrapper = mount(defineComponent({ render: () => h(TooltipProvider, () => h(CreateNetworkView)) }), {
      global: { plugins: [pinia, router, [VueQueryPlugin, { queryClient }]], config: { errorHandler: (e: unknown) => { errors.push(e) } } },
    })
    await flushPromises()
    expect(errors).toEqual([])
    expect(wrapper.text()).toContain('Standard network')
    expect(wrapper.text()).toContain('Free')
    expect(wrapper.text()).toContain('Networks of this type are free')
    expect(wrapper.text()).not.toContain('Plus tax')
  })
})
