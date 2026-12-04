import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { createPinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'

import type { Volume } from '@/lib/compute'

import VolumeActions from '../VolumeActions.vue'

const volume = {
  id: 'v1', name: 'web-boot', size_gb: 40, status: 'attached', busy: false, kind: 'boot', billing_cycle: 'hourly', paid_monthly: false, billing_switch: null, failure_message: null,
  region: { id: 'r1', code: 'in-mum-1', name: 'Mumbai', country_code: 'IN' }, storage_class: { id: 'c1', name: 'SSD' }, plan: null, project: { id: 'p1', name: 'Default' },
  virtual_machine: { id: 'm1', name: 'web' }, device: '/dev/vda', price: null, created_at: '2026-12-04T00:00:00Z', ready_at: '2026-12-04T00:00:00Z',
} as unknown as Volume

describe('VolumeActions', () => {
  // It once failed while setting up (a value read before it was declared), so no volume had a menu at all.
  it('renders its menu button for a boot disk without errors', () => {
    const errors: unknown[] = []
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:p(.*)*', component: { template: '<div />' } }] })
    const wrapper = mount(VolumeActions, {
      props: { org: 'o1', volume },
      global: { plugins: [createPinia(), router, [VueQueryPlugin, { queryClient: new QueryClient({ defaultOptions: { queries: { retry: false } } }) }]], config: { errorHandler: (e: unknown) => { errors.push(e) } } },
    })
    expect(errors).toEqual([])
    expect(wrapper.find('button').exists()).toBe(true)
  })
})
