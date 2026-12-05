import { afterEach, describe, expect, it } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { createPinia, setActivePinia } from 'pinia'
import { TooltipProvider } from 'reka-ui'
import { defineComponent, h } from 'vue'

import type { Cluster } from '@/lib/kubernetes'

import ClusterActions from '../ClusterActions.vue'

const cluster: Cluster = {
  id: 'c1', name: 'prod', status: 'running', pending_operation: null, busy: false, region: { id: 'r1', name: 'Mumbai' }, version: { id: 'v1', name: '1.26.0' },
  plan: { id: 's1', name: 'Basic', cpu: 2, memory_mb: 4096 }, control_nodes: 1, ha: false, workers: 2, autoscaling: null, ssh_key: null, public_ip: '203.0.113.10',
  endpoint: null, failure_message: null, project_id: null, created_at: '2026-12-06T10:00:00Z', ready_at: null, node_disk_gb: 30,
  cost: { currency: 'INR', per_hour: '10.00', per_month: '7300.00', autoscaling: null, parts: [] },
}

async function open(button: string, data: [unknown[], unknown][]) {
  const errors: unknown[] = []
  setActivePinia(createPinia())
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false, enabled: false } } })
  for (const [key, value] of data) queryClient.setQueryData(key, value)
  const wrapper = mount(defineComponent({ render: () => h(TooltipProvider, () => h(ClusterActions, { org: 'o1', cluster, variant: 'buttons' })) }), {
    attachTo: document.body, global: { plugins: [[VueQueryPlugin, { queryClient }]], config: { errorHandler: (e: unknown) => { errors.push(e) } } },
  })
  await wrapper.findAll('button').find((b) => b.text().includes(button))!.trigger('click')
  await flushPromises()
  return { wrapper, errors }
}

afterEach(() => { document.body.innerHTML = '' })

describe('ClusterActions', () => {
  it('shows what scaling costs, now and after, with the change', async () => {
    const { errors } = await open('Scale', [[['kubernetes-options', 'o1'], { max_workers: 50, regions: [{ id: 'r1', name: 'Mumbai', country_code: 'IN', versions: [],
      plans: [{ id: 's1', name: 'Basic', cpu: 2, memory_mb: 4096, disk_gb: 0, price_per_hour: { amount: '3.00', currency: 'INR' } }] }] }],
    [['kubernetes-estimate', 'o1', 'c1', 4, 's1'], { currency: 'INR', per_hour: '16.00', per_month: '11680.00', nodes: 5, node_disk_gb: 30 }]])
    expect(errors).toEqual([])
    const input = document.body.querySelector<HTMLInputElement>('#scale-workers')!
    input.value = '4'
    input.dispatchEvent(new Event('input'))
    await flushPromises()
    const text = document.body.textContent ?? ''
    expect(text).toContain('₹7,300.00')
    expect(text).toContain('₹11,680.00')
    expect(text).toContain('+₹4,380.00')
    expect(text).toContain('new nodes from when they join')
  })
})
