import { describe, expect, it } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { createPinia, setActivePinia } from 'pinia'
import { TooltipProvider } from 'reka-ui'
import { defineComponent, h } from 'vue'

import type { Machine } from '@/lib/compute'

import MachineMetricsTab from '../MachineMetricsTab.vue'

describe('MachineMetricsTab', () => {
  it('keeps the charts first, with an Alerts button that says what is firing', async () => {
    const errors: unknown[] = []
    setActivePinia(createPinia())
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false, enabled: false } } })
    queryClient.setQueryData(['machine-alerts', 'o1', 'm1'], { data: [{ id: 'a1', metric: 'cpu', threshold: '90', unit: '%', duration_minutes: 10, is_enabled: true, state: 'firing',
      description: 'CPU above 90 % for 10 minutes', created_at: '2026-12-06T10:00:00Z' }], incidents: [], meta: { metrics: { cpu: { label: 'CPU', unit: '%' } }, durations: [10], max: 10 } })
    const wrapper = mount(defineComponent({ render: () => h(TooltipProvider, () => h(MachineMetricsTab, { org: 'o1', machine: { id: 'm1', status: 'running', boot_disk_separate: true, size: { cpu: 2, memory_mb: 4096 } } as unknown as Machine })) }), {
      global: { plugins: [[VueQueryPlugin, { queryClient }]], config: { errorHandler: (e: unknown) => { errors.push(e) } } },
    })
    await flushPromises()
    expect(errors).toEqual([])
    const button = wrapper.findAll('button').find((b) => b.text().startsWith('Alerts'))
    expect(button?.text()).toContain('1 firing')
    expect(wrapper.html().indexOf('aria-label="Time range"')).toBeLessThan(wrapper.html().indexOf('id="machine-alerts"'))   // alerts below
  })
})
