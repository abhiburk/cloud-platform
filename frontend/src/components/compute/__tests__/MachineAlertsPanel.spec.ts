import { afterEach, describe, expect, it } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { createPinia, setActivePinia } from 'pinia'
import { TooltipProvider } from 'reka-ui'
import { defineComponent, h } from 'vue'

import type { Machine } from '@/lib/compute'

import MachineAlertsPanel from '../MachineAlertsPanel.vue'

const machine = { id: 'm1', boot_disk_separate: true } as unknown as Machine
const list = {
  data: [{ id: 'a1', metric: 'cpu', threshold: '90', unit: '%', duration_minutes: 10, is_enabled: true, state: 'firing', description: 'CPU above 90 % for 10 minutes', created_at: '2026-12-06T10:00:00Z' }],
  incidents: [{ id: 'i1', rule_id: 'a1', alert: 'CPU above 90 % for 10 minutes', unit: '%', peak: '97.50', started_at: '2026-12-06T10:10:00Z', resolved_at: null, resolution: null }],
  meta: { metrics: { cpu: { label: 'CPU', unit: '%' }, memory: { label: 'Memory', unit: '%' }, disk: { label: 'Boot disk used', unit: '%' }, network_out: { label: 'Outbound traffic', unit: 'Mbps' } }, durations: [5, 10, 15, 30, 60], max: 10 },
}

afterEach(() => { document.body.innerHTML = '' })

describe('MachineAlertsPanel', () => {
  it('shows alerts with their state and recent incidents, and opens the add form', async () => {
    const errors: unknown[] = []
    setActivePinia(createPinia())
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false, enabled: false } } })
    queryClient.setQueryData(['machine-alerts', 'o1', 'm1'], list)
    const wrapper = mount(defineComponent({ render: () => h(TooltipProvider, () => h(MachineAlertsPanel, { org: 'o1', machine, canManage: true })) }), {
      attachTo: document.body, global: { plugins: [[VueQueryPlugin, { queryClient }]], config: { errorHandler: (e: unknown) => { errors.push(e) } } },
    })
    await flushPromises()
    expect(errors).toEqual([])
    expect(wrapper.text()).toContain('CPU above 90 % for 10 minutes')
    expect(wrapper.text()).toContain('Firing')
    expect(wrapper.text()).toContain('peak 97.5 %')
    expect(wrapper.text()).toContain('still firing')
    await wrapper.findAll('button').find((b) => b.text().includes('Add alert'))!.trigger('click')
    await flushPromises()
    expect(document.body.textContent).toContain('the alert fires when every reading')
    expect(errors).toEqual([])
  })
})
