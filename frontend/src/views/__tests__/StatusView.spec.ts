import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'

import { api } from '@/lib/api'

import StatusView, { type Status } from '../StatusView.vue'

const status: Status = {
  state: 'maintenance', text: 'Maintenance in progress', updated_at: '2026-12-10T10:00:00Z',
  regions: [{ code: 'in-mum-1', name: 'Mumbai', location: 'India', country_code: 'IN', state: 'maintenance', text: 'Network maintenance' },
    { code: 'de-fra-1', name: 'Frankfurt', location: null, country_code: 'DE', state: 'operational', text: 'Operational' }],
  current: [{ id: 'n1', kind: 'maintenance', kind_label: 'Planned maintenance', title: 'Network maintenance', message: '<p>Short <strong>break</strong>.</p>',
    starts_at: '2026-12-10T09:00:00Z', ends_at: '2026-12-10T11:00:00Z', regions: ['Mumbai'] }],
  upcoming: [], recent: [],
}

describe('StatusView', () => {
  it('shows the overall state, every region and what is under way', async () => {
    const errors: unknown[] = []
    const pinia = createPinia()
    setActivePinia(pinia)
    vi.spyOn(api, 'get').mockResolvedValue({ data: { data: status } })
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:p(.*)*', component: { template: '<div />' } }] })
    const wrapper = mount(StatusView, { global: { plugins: [pinia, router, [VueQueryPlugin, { queryClient: new QueryClient() }]], config: { errorHandler: (e: unknown) => { errors.push(e) } } } })
    await flushPromises()
    expect(errors).toEqual([])
    expect(wrapper.find('[data-testid="overall"]').text()).toContain('Maintenance in progress')
    expect(wrapper.find('[data-region="in-mum-1"]').text()).toContain('Maintenance')
    expect(wrapper.find('[data-region="de-fra-1"]').text()).toContain('Operational')
    expect(wrapper.find('[data-notice="n1"]').html()).toContain('<strong>break</strong>')
    expect(wrapper.text()).toContain('Under way')
  })
})
