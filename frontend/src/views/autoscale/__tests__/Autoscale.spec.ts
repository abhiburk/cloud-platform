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

const counters = [{ id: 'cpu', name: 'VM CPU - average percentage', source: 'CPU' }, { id: 'lb', name: 'Load Balancer - average connections per vm', source: 'VIRTUALROUTER' }]
const group: AutoscaleGroup = { id: 'g1', name: 'web-asg', status: 'active', pending_operation: null, busy: false, failure_message: null, project_id: 'p1',
  region: { id: 'r1', name: 'Mumbai' }, network: { id: 'n1', name: 'web-net' }, address: '103.21.58.77', public_ip_id: 'ip1',
  load_balancer: { id: 'lb1', public_port: 80, private_port: 8080, algorithm: 'roundrobin', status: 'active' },
  plan: { id: 's1', name: 'Starter', cpu: 1, memory_mb: 1024, disk_gb: 25 }, image: { id: 'i1', name: 'Ubuntu 24.04 LTS' }, ssh_key_names: 'laptop', boot_disk_gb: null,
  min_members: 2, max_members: 4, member_count: 3, interval_seconds: 30, expunge_grace_seconds: 30, affinity_group_ids: [], has_user_data: true,
  policies: [{ action: 'ScaleUp', name: 'cpu-high', duration_seconds: 120, quiet_seconds: 300, conditions: [{ counter_id: 'cpu', counter_name: 'VM CPU - average percentage', operator: 'GT', threshold: 70 }] },
    { action: 'ScaleDown', name: 'idle', duration_seconds: 300, quiet_seconds: 300, conditions: [{ counter_id: 'cpu', counter_name: 'VM CPU - average percentage', operator: 'LT', threshold: 30 }] }],
  members: [{ id: 'm1', name: 'autoScaleVm-web-asg-a1', state: 'Running', private_ip: '10.1.1.20', joined_at: '2026-12-06T10:00:00Z', removed_at: null },
    { id: 'm2', name: 'autoScaleVm-web-asg-b2', state: 'Running', private_ip: '10.1.1.21', joined_at: '2026-12-06T10:05:00Z', removed_at: null },
    { id: 'm3', name: 'autoScaleVm-web-asg-c3', state: 'Running', private_ip: '10.1.1.22', joined_at: '2026-12-06T10:10:00Z', removed_at: null },
    { id: 'm4', name: 'autoScaleVm-web-asg-d4', state: 'Destroyed', private_ip: '10.1.1.23', joined_at: '2026-12-06T09:00:00Z', removed_at: '2026-12-06T09:40:00Z' }],
  cost: { currency: 'INR', per_machine_hour: '1.5', per_hour: '4.5', per_month: '3285.00', min_per_hour: '3', max_per_hour: '6', min_per_month: '2190.00', max_per_month: '4380.00' },
  ready_at: '2026-12-06T10:00:00Z', created_at: '2026-12-06T09:58:00Z' }
const options: AutoscaleOptions = {
  networks: [{ id: 'n1', name: 'web-net', kind: 'isolated', project_id: null, cidr: '10.1.1.0/24', region: { id: 'r1', name: 'Mumbai' }, counters,
    load_balancers: [{ id: 'lb1', name: 'web', address: '103.21.58.77', public_port: 80, private_port: 8080, algorithm: 'roundrobin', public_ip_id: 'ip1' }] }],
  max_members: 10, default_disk_gb: 30,
}
const price = (amount: string) => ({ unit: 'hour', amount: { amount, currency: 'INR' }, monthly: null, excludes_tax: true })
const catalog = {
  billing_cycles: [{ code: 'hourly', label: 'Hourly', unit: 'hour' }],
  regions: [{ id: 'r1', code: 'in-mum-1', name: 'Mumbai', location: 'Mumbai', country_code: 'IN', icon_url: null }],
  images: [{ name: 'Ubuntu 24.04 LTS', os_family: 'linux', os_name: 'Ubuntu', os_version: '24.04', icon_url: null, min_disk_gb: 10, licence: null, access: { password: false, ssh_key: true }, regions: [{ region_id: 'r1', image_id: 'i1' }] }],
  sizes: [{ id: 's1', code: 'starter', name: 'Starter', cpu: 1, memory_mb: 1024, disk_gb: 25, region_ids: ['r1'], prices: { hourly: price('1.50') }, price: price('1.50'), paid_monthly: null },
    { id: 's3', code: 'compact', name: 'Compact', cpu: 1, memory_mb: 1024, disk_gb: 0, region_ids: ['r1'], prices: { hourly: price('1.00') }, price: price('1.00'), paid_monthly: null },
    { id: 's2', code: 'custom', name: 'Custom', cpu: 1, memory_mb: 1024, disk_gb: 0, region_ids: ['r1'], prices: { hourly: price('0.55') }, price: price('0.55'), paid_monthly: null,
      custom: { min_cpu: 1, max_cpu: 16, min_memory_gb: 1, max_memory_gb: 64, min_memory_per_cpu_gb: 1, max_memory_per_cpu_gb: 8, memory_prices: { hourly: price('0.25') } } }],
  network_offerings: [], storage_classes: [{ id: 'c1', code: 'ssd', name: 'SSD', description: null, prices: { hourly: price('0.011') }, paid_monthly: null, region_ids: ['r1'],
    plans: [{ id: 'v1', name: 'Small', size_gb: 50, region_ids: ['r1'] }, { id: 'v2', name: 'Big', size_gb: 100, region_ids: ['r1'] }, { id: 'v3', name: 'Elsewhere', size_gb: 200, region_ids: ['r9'] }] }], addons: [], services: [], one_time: [], extras: [],
  disk: { name: 'SSD', prices: { hourly: price('0.011') }, paid_monthly: null, min_boot_gb: 10, min_gb: 10, max_gb: 2000, max_volumes_with_machine: 4 },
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
    await wrapper.find('[aria-label="Delete web-asg"]').trigger('click')
    await flushPromises()
    expect(document.body.textContent).toContain('Type web-asg to confirm')
  })

  it('creates a group in the machine flow: zone, template, fixed plans, network, load balancer, policies with conditions, settings with tooltips', async () => {
    const { wrapper, errors } = await render(CreateAutoscaleGroupView, '/autoscale-groups/create', [[['autoscale-options', 'o1'], options], [['catalog', 'o1'], catalog], [['onboarding', 'o1'], { ready_for_service: true }]])
    expect(errors).toEqual([])
    const text = wrapper.text()
    for (const step of ['1. Zone', '2. Template', '3. Compute plan', '4. Disk', '5. Network', '6. Load balancer', '7. Scale-up policies', '8. Scale-down policies', '9. Advanced mode', '10. Name and size'])
      expect(text).toContain(step)
    expect(text).toContain('₹1.50/h per machine')
    expect(text).toContain('Custom: not for autoscaling')
    expect(text).toContain('This plan includes its boot disk (25 GB)')
    expect(text).toContain('103.21.58.77:80 → port 8080')
    expect(text).toContain('₹1.50 – ₹4.50')   // 1 to 3 machines
    expect(text).toContain('keep data elsewhere')
    expect(wrapper.find('[aria-label="About Polling interval (sec)"]').exists()).toBe(true)
    expect(wrapper.find('[aria-label="About Quiet time (sec)"]').exists()).toBe(true)
    await wrapper.findAll('button').find((b) => b.text().includes('Add scale-up policy'))!.trigger('click')
    expect(wrapper.text()).toContain('Scale-up policy 2')
    // A plan without a disk: the disk is a storage plan's size or a custom one.
    await wrapper.findAll('button[role="radio"]').find((b) => b.text().includes('Compact'))!.trigger('click')
    expect(wrapper.text()).toContain('50 GB')
    expect(wrapper.text()).toContain('₹0.55/h')   // 50 GB × ₹0.011
    await wrapper.findAll('button[role="radio"]').find((b) => b.text().includes('Custom size'))!.trigger('click')
    expect(wrapper.find('#asg-disk').exists()).toBe(true)
    await wrapper.find('[aria-label="Remove scale-down policy 1"]').trigger('click')
    expect(wrapper.text()).toContain('Add at least one scale-down policy.')
  })

  it('shows a group: machines with a console, rules, billing', async () => {
    const { wrapper, errors, router } = await render(AutoscaleGroupDetailView, '/autoscale-groups/g1', [[['autoscale-group', 'o1', 'g1'], group], [['autoscale-options', 'o1'], options]])
    expect(errors).toEqual([])
    expect(wrapper.text()).toContain('103.21.58.77:80')
    expect(wrapper.text()).toContain('autoScaleVm-web-asg-a1')
    expect(wrapper.text()).toContain('1 removed recently')
    expect(wrapper.find('[aria-label="Console of autoScaleVm-web-asg-a1"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('Pause')
    expect(wrapper.find('[aria-label="Actions for web-asg"]').exists()).toBe(false)   // no ⋯ menu: the actions are buttons
    expect(wrapper.findAll('button').some((b) => b.text() === 'Delete')).toBe(true)
    expect(wrapper.text()).toContain('VM CPU - average percentage > 70 for 120 s')
    for (const [tab, text] of [['rules', 'Scale-down policy 1'], ['billing', 'Per machine']]) {
      await router.push(`/autoscale-groups/g1/${tab}`)
      await flushPromises()
      expect(errors).toEqual([])
      expect(wrapper.text()).toContain(text)
    }
  })
})
