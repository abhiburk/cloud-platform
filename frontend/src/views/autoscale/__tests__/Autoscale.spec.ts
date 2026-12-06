import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { createPinia, setActivePinia } from 'pinia'
import { TooltipProvider } from 'reka-ui'
import { defineComponent, h, type Component } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'

import { useAuth } from '@/stores/auth'
import type { AutoscaleGroup, AutoscaleOptions } from '@/lib/autoscale'

import AutoscaleGroupDetailView from '../AutoscaleGroupDetailView.vue'
import AutoscaleGroupsView from '../AutoscaleGroupsView.vue'
import CreateAutoscaleGroupView from '../CreateAutoscaleGroupView.vue'

const group: AutoscaleGroup = { id: 'g1', name: 'web-asg', status: 'active', pending_operation: null, busy: false, failure_message: null, project_id: 'p1',
  region: { id: 'r1', name: 'Mumbai' }, network: { id: 'n1', name: 'web-net' }, address: '103.21.58.77', public_ip_id: 'ip1',
  load_balancer: { id: 'lb1', public_port: 80, private_port: 8080, algorithm: 'roundrobin', status: 'active' },
  plan: { id: 's1', name: 'Starter', cpu: 1, memory_mb: 1024, disk_gb: 25 }, image: { id: 'i1', name: 'Ubuntu 24.04 LTS' }, ssh_key_name: 'laptop', boot_disk_gb: null,
  min_members: 2, max_members: 4, member_count: 3,
  scale_up: { metric: 'cpu', threshold: 70, minutes: 3, text: 'CPU above 70 % for 3 minutes' }, scale_down: { metric: 'cpu', threshold: 30, minutes: 10, text: 'CPU below 30 % for 10 minutes' },
  members: [{ id: 'm1', name: 'autoScaleVm-web-asg-a1', state: 'Running', private_ip: '10.1.1.20', joined_at: '2026-12-06T10:00:00Z', removed_at: null },
    { id: 'm2', name: 'autoScaleVm-web-asg-b2', state: 'Running', private_ip: '10.1.1.21', joined_at: '2026-12-06T10:05:00Z', removed_at: null },
    { id: 'm3', name: 'autoScaleVm-web-asg-c3', state: 'Running', private_ip: '10.1.1.22', joined_at: '2026-12-06T10:10:00Z', removed_at: null },
    { id: 'm4', name: 'autoScaleVm-web-asg-d4', state: 'Destroyed', private_ip: '10.1.1.23', joined_at: '2026-12-06T09:00:00Z', removed_at: '2026-12-06T09:40:00Z' }],
  cost: { currency: 'INR', per_machine_hour: '1.5', per_hour: '4.5', per_month: '3285.00', min_per_hour: '3', max_per_hour: '6', min_per_month: '2190.00', max_per_month: '4380.00' },
  ready_at: '2026-12-06T10:00:00Z', created_at: '2026-12-06T09:58:00Z' }
const options: AutoscaleOptions = {
  networks: [{ id: 'n1', name: 'web-net', project_id: 'p1', region: { id: 'r1', name: 'Mumbai' }, public_ips: [{ id: 'ip1', address: '103.21.58.77' }] }],
  plans: [{ id: 's1', name: 'Starter', cpu: 1, memory_mb: 1024, disk_gb: 25, region_ids: ['r1'], price_per_hour: { amount: '1.50', currency: 'INR' } }],
  images: [{ id: 'i1', name: 'Ubuntu 24.04 LTS', os_family: 'linux', min_disk_gb: 10, region_ids: ['r1'] }],
  max_members: 10, default_disk_gb: 30,
}

async function render(view: Component, path: string, data: [unknown[], unknown][]) {
  const errors: unknown[] = []
  vi.stubGlobal('localStorage', { getItem: () => 'cards', setItem: () => {}, removeItem: () => {} })
  const pinia = createPinia()
  setActivePinia(pinia)
  ;(useAuth() as unknown as { user: unknown }).user = { id: 'u1', permissions: [], current_organization: { id: 'o1', name: 'Globex', role: 'owner', permissions: ['resources.manage', 'resources.view'] }, organization_count: 1 }
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false, enabled: false } } })
  for (const [key, value] of data) queryClient.setQueryData(key, value)
  const router = createRouter({ history: createMemoryHistory(), routes: [
    { path: '/autoscale-groups/create', name: 'autoscale.create', component: view },
    { path: '/autoscale-groups/:group/:tab?', name: 'autoscale.show', component: view },
    { path: '/autoscale-groups', name: 'autoscale.index', component: view },
    { path: '/networks/:network', name: 'networks.show', component: { template: '<div />' } },
    { path: '/networks/create', name: 'networks.create', component: { template: '<div />' } },
    { path: '/:p(.*)*', name: 'any', component: { template: '<div />' } },
  ] })
  await router.push(path)
  const wrapper = mount(defineComponent({ render: () => h(TooltipProvider, () => h(view)) }), {
    global: { plugins: [pinia, router, [VueQueryPlugin, { queryClient }]], config: { errorHandler: (e: unknown) => { errors.push(e) } } },
  })
  await flushPromises()
  return { wrapper, errors, router }
}

describe('Autoscale group views', () => {
  it('lists groups with their machines, address and cost', async () => {
    const { wrapper, errors } = await render(AutoscaleGroupsView, '/autoscale-groups', [[['autoscale-groups', 'o1'], [group]]])
    expect(errors).toEqual([])
    expect(wrapper.text()).toContain('web-asg')
    expect(wrapper.text()).toContain('of 2–4 machines')
    expect(wrapper.text()).toContain('103.21.58.77:80')
    expect(wrapper.text()).toContain('₹4.50/h now')
  })

  it('creates a group with the price at its minimum and maximum and a yellow note about data', async () => {
    const { wrapper, errors } = await render(CreateAutoscaleGroupView, '/autoscale-groups/create', [[['autoscale-options', 'o1'], options], [['onboarding', 'o1'], { ready_for_service: true }]])
    expect(errors).toEqual([])
    expect(wrapper.text()).toContain('₹1.50/h per machine')
    expect(wrapper.text()).toContain('₹3.00 – ₹6.00')   // 2 to 4 machines
    expect(wrapper.text()).toContain('keep data elsewhere')
    expect(wrapper.text()).toContain('Add a machine when')
  })

  it('shows a group: machines with a console, rules, billing', async () => {
    const { wrapper, errors, router } = await render(AutoscaleGroupDetailView, '/autoscale-groups/g1', [[['autoscale-group', 'o1', 'g1'], group]])
    expect(errors).toEqual([])
    expect(wrapper.text()).toContain('103.21.58.77:80')
    expect(wrapper.text()).toContain('autoScaleVm-web-asg-a1')
    expect(wrapper.text()).toContain('1 removed recently')
    expect(wrapper.find('[aria-label="Console of autoScaleVm-web-asg-a1"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('Pause')
    for (const [tab, text] of [['rules', 'Remove a machine when'], ['billing', 'Per machine']]) {
      await router.push(`/autoscale-groups/g1/${tab}`)
      await flushPromises()
      expect(errors).toEqual([])
      expect(wrapper.text()).toContain(text)
    }
  })
})
