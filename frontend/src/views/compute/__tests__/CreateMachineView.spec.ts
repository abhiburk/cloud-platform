import { describe, expect, it } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { createPinia, setActivePinia } from 'pinia'
import { TooltipProvider } from 'reka-ui'
import { defineComponent, h } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'

import { useAuth } from '@/stores/auth'

import CreateMachineView from '../CreateMachineView.vue'

const price = (amount: string) => ({ unit: 'hour', amount: { amount, currency: 'INR' }, monthly: null, excludes_tax: true })
// A custom plan (docs/CUSTOM_COMPUTE.md): priced per vCPU and per GB; the customer picks both.
const catalog = {
  billing_cycles: [{ code: 'hourly', label: 'Hourly', unit: 'hour', months: 0, payable_monthly: false }],
  regions: [{ id: 'r1', code: 'in-mum-1', name: 'Mumbai', location: 'Mumbai', country_code: 'IN', icon_url: null }],
  images: [{ name: 'Ubuntu 24.04 LTS', os_family: 'linux', os_name: 'Ubuntu', os_version: '24.04', icon_url: null, min_disk_gb: 10, licence: null, access: { password: false, ssh_key: true }, regions: [{ region_id: 'r1', image_id: 'i1' }] }],
  sizes: [{ id: 's1', code: 'custom', name: 'Custom', cpu: 1, memory_mb: 1024, disk_gb: 0, region_ids: ['r1'], prices: { hourly: price('0.55') }, price: price('0.55'), paid_monthly: null,
    custom: { min_cpu: 1, max_cpu: 16, min_memory_gb: 1, max_memory_gb: 64, min_memory_per_cpu_gb: 1, max_memory_per_cpu_gb: 8, memory_prices: { hourly: price('0.25') } } }],
  network_offerings: [], storage_classes: [], addons: [], services: [], one_time: [], extras: [],
  disk: { name: 'SSD', prices: { hourly: price('0.011') }, paid_monthly: null, min_boot_gb: 10, min_gb: 10, max_gb: 2000, max_volumes_with_machine: 4 },
  public_ipv4: null,
}

describe('CreateMachineView', () => {
  it('shows a custom plan with its unit prices and the vCPU and memory pickers', async () => {
    const errors: unknown[] = []
    const pinia = createPinia()
    setActivePinia(pinia)
    ;(useAuth() as unknown as { user: unknown }).user = { id: 'u1', permissions: [], current_organization: { id: 'o1', name: 'Globex', role: 'owner', permissions: [] }, organization_count: 1 }
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false, enabled: false } } })
    queryClient.setQueryData(['catalog', 'o1'], catalog)
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:p(.*)*', component: { template: '<div />' } }] })
    const wrapper = mount(defineComponent({ render: () => h(TooltipProvider, () => h(CreateMachineView)) }), {
      global: { plugins: [pinia, router, [VueQueryPlugin, { queryClient }]], stubs: { RouterLink: { template: '<a><slot /></a>' } }, config: { errorHandler: (e: unknown) => { errors.push(e) } } },
    })
    await flushPromises()
    expect(errors).toEqual([])
    const text = wrapper.text()
    expect(text).toContain('1–16 vCPU')
    expect(text).toContain('per vCPU')
    expect(text).toContain('₹0.25')
    expect(wrapper.find('input[aria-label="vCPU"]').exists()).toBe(true)
    expect(wrapper.find('input[aria-label="Memory in GB"]').exists()).toBe(true)
    expect(text).toContain('priced per vCPU and per GB')
  })
})
