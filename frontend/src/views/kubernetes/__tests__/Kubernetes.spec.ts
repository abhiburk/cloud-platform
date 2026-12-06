import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { createPinia, setActivePinia } from 'pinia'
import { TooltipProvider } from 'reka-ui'
import { defineComponent, h, type Component } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'

import { useAuth } from '@/stores/auth'
import type { Cluster } from '@/lib/kubernetes'

import ClusterDetailView from '../ClusterDetailView.vue'
import ClustersView from '../ClustersView.vue'
import CreateClusterView from '../CreateClusterView.vue'

const cluster: Cluster = {
  id: 'c1', name: 'prod', status: 'running', pending_operation: null, busy: false, region: { id: 'r1', name: 'Mumbai' }, version: { id: 'v1', name: '1.26.0', semantic_version: '1.26.0' },
  plan: { id: 's1', name: 'Standard', cpu: 2, memory_mb: 4096 }, control_nodes: 3, ha: true, workers: 2, autoscaling: { min: 2, max: 5 }, ssh_key: 'laptop',
  public_ip: '203.0.113.10', endpoint: 'https://203.0.113.10:6443', failure_message: null, project_id: 'p1', created_at: '2026-12-06T10:00:00Z', ready_at: '2026-12-06T10:05:00Z',
  nodes: [{ id: 'n1', name: 'prod-control-a1', role: 'control', state: 'Running', private_ip: '10.1.1.10', joined_at: '2026-12-06T10:05:00Z', disk_gb: 30 },
    { id: 'n2', name: 'prod-node-b2', role: 'worker', state: 'Running', private_ip: '10.1.1.11', joined_at: '2026-12-06T10:05:00Z', disk_gb: 30 }],
  events: [{ action: 'create', outcome: 'succeeded', message: null, at: '2026-12-06T10:05:00Z' }], node_disk_gb: null, upgrades: [{ id: 'v2', name: '1.27.3' }],
  cost: { currency: 'INR', per_hour: '9.50', per_month: '6935.00', autoscaling: { min_workers: 2, max_workers: 5, min_per_hour: '9.50', max_per_hour: '15.50', min_per_month: '6935.00', max_per_month: '11315.00' },
    parts: [{ part: 'cluster', quantity: 1, unit: 'cluster', rate: '2.00' }, { part: 'nodes', quantity: 5, unit: 'node', rate: '1.00' }, { part: 'disks', quantity: 150, unit: 'GB', rate: '0.01' },
      { part: 'public_ipv4', quantity: 1, unit: 'address', rate: '1.00' }] },
}
const options = { max_workers: 50, regions: [{ id: 'r1', name: 'Mumbai', country_code: 'IN',
  versions: [{ id: 'v1', name: '1.26.0', min_cpu: 2, min_memory_mb: 2048, supports_ha: true, supports_autoscaling: true }],
  plans: [{ id: 's0', name: 'Tiny', cpu: 1, memory_mb: 1024, disk_gb: 0 }, { id: 's1', name: 'Standard', cpu: 2, memory_mb: 4096, disk_gb: 0 }] }] }
const rules = { public_ip: '203.0.113.10', firewall: [{ protocol: 'tcp', start_port: 6443, end_port: 6443, cidrs: '0.0.0.0/0' }],
  port_forwarding: [{ protocol: 'tcp', public_start: 2222, public_end: 2222, private_start: 22, private_end: 22, virtual_machine_name: 'prod-control-a1' }],
  load_balancing: [{ name: 'prod-api', algorithm: 'roundrobin', protocol: 'tcp', public_port: 6443, private_port: 6443, nodes: ['prod-control-a1'] }] }

async function render(view: Component, path: string, data: [unknown[], unknown][]) {
  const errors: unknown[] = []
  const pinia = createPinia()
  setActivePinia(pinia)
  ;(useAuth() as unknown as { user: unknown }).user = { id: 'u1', permissions: [], current_organization: { id: 'o1', name: 'Globex', role: 'owner', permissions: ['resources.manage', 'resources.view'] }, organization_count: 1 }
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false, enabled: false } } })
  for (const [key, value] of data) queryClient.setQueryData(key, value)
  const router = createRouter({ history: createMemoryHistory(), routes: [
    { path: '/kubernetes/:cluster/:tab?', name: 'kubernetes.show', component: view },
    { path: '/:p(.*)*', name: 'any', component: view },
    { path: '/k/create', name: 'kubernetes.create', component: { template: '<div />' } },
    { path: '/k', name: 'kubernetes.index', component: { template: '<div />' } },
    { path: '/vm/create', name: 'virtual-machines.create', component: { template: '<div />' } },
    { path: '/ssh-keys', name: 'ssh-keys.index', component: { template: '<div />' } },
  ] })
  await router.push(path)
  const wrapper = mount(defineComponent({ render: () => h(TooltipProvider, () => h(view)) }), {
    global: { plugins: [pinia, router, [VueQueryPlugin, { queryClient }]], config: { errorHandler: (e: unknown) => { errors.push(e) } } },
  })
  await flushPromises()
  return { wrapper, errors, router }
}

describe('Kubernetes views', () => {
  it('lists clusters as cards and as a table, with their nodes, autoscaling, address and cost', async () => {
    for (const mode of ['cards', 'list']) {
      vi.stubGlobal('localStorage', { getItem: () => mode, setItem: () => {}, removeItem: () => {} })
      const { wrapper, errors } = await render(ClustersView, '/kubernetes', [[['kubernetes', 'o1'], [cluster]]])
      expect(errors).toEqual([])
      expect(wrapper.text()).toContain('prod')
      expect(wrapper.text()).toContain('3 control · 2 workers')
      expect(wrapper.text()).toContain('2–5')
      expect(wrapper.text()).toContain('203.0.113.10')
      expect(wrapper.text()).toContain('6,935')
      expect(wrapper.find('table').exists()).toBe(mode === 'list')
    }
  })

  it('offers only the plans meeting the version\'s minimum when creating', async () => {
    const { wrapper, errors } = await render(CreateClusterView, '/kubernetes/create', [[['kubernetes-options', 'o1'], options], [['onboarding', 'o1'], { ready_for_service: true }]])
    expect(errors).toEqual([])
    expect(wrapper.text()).toContain('1.26.0')
    expect(wrapper.text()).toContain('Standard')
    expect(wrapper.text()).not.toContain('Tiny')
    expect(wrapper.text()).toContain('High availability')
    expect(wrapper.text()).toContain('Disk per node (GB)')
  })

  it('shows every tab of a cluster: overview, access, instances and the rules on its IP', async () => {
    const data: [unknown[], unknown][] = [[['kubernetes-cluster', 'o1', 'c1'], cluster], [['kubernetes-rules', 'o1', 'c1'], rules]]
    const { wrapper, errors, router } = await render(ClusterDetailView, '/kubernetes/c1', data)
    expect(errors).toEqual([])
    expect(wrapper.text()).toContain('1.26.0')
    expect(wrapper.text()).toContain('3 nodes · HA')
    expect(wrapper.text()).toContain('On · 2 to 5 workers')
    expect(wrapper.text()).toContain('prod-node-b2')   // Instances first
    for (const [tab, text] of [['access', 'Download kubectl for Kubernetes 1.26.0'], ['billing', 'One more worker adds'], ['instances', '30 GB'], ['firewall', '0.0.0.0/0'], ['port-forwarding', '2222'], ['load-balancing', 'prod-api'], ['activity', 'Created']]) {
      await router.push(`/kubernetes/c1/${tab}`)
      await flushPromises()
      expect(errors).toEqual([])
      expect(wrapper.text()).toContain(text)
    }
    await router.push('/kubernetes/c1/instances')
    await flushPromises()
    expect(wrapper.text()).not.toContain('Remove')   // autoscaling sets the workers
    expect(wrapper.text()).toContain('Console')
    await router.push('/kubernetes/c1/billing')
    await flushPromises()
    expect(wrapper.text()).toContain('Node disks')
    expect(wrapper.text()).toContain('11,315')   // the autoscaling maximum
    expect(wrapper.text()).toContain('15.50/h')
    await router.push('/kubernetes/c1/access')
    await flushPromises()
    expect(wrapper.html()).toContain('https://dl.k8s.io/release/v1.26.0/bin/windows/amd64/kubectl.exe')
    expect(wrapper.text()).toContain('kubectl --kubeconfig ~/Downloads/prod.kubeconfig get pods --all-namespaces')
    expect(wrapper.text()).toContain('get services --all-namespaces')
    expect(wrapper.text()).toContain('kubernetes-dashboard-admin-user')
  })
})
