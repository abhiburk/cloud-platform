import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { createPinia, setActivePinia } from 'pinia'
import { TooltipProvider } from 'reka-ui'
import { defineComponent, h, type Component } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'

import { useAuth } from '@/stores/auth'
import type { Bucket } from '@/lib/objectStorage'

import BucketDetailView from '../BucketDetailView.vue'
import BucketsView from '../BucketsView.vue'
import CreateBucketView from '../CreateBucketView.vue'

const bucket: Bucket = { id: 'b1', name: 'media-assets', status: 'ready', busy: false, region: { id: 'r1', name: 'Mumbai', country_code: 'IN' }, project_id: 'p1',
  endpoint: 'https://s3.example.com', url: 'https://s3.example.com/media-assets', size_bytes: 2.5 * 1024 ** 3, size_read_at: '2026-12-06T10:55:00Z', quota_gb: 50,
  policy: 'public', versioning: true, failure_message: null, created_at: '2026-12-06T10:00:00Z', ready_at: '2026-12-06T10:01:00Z' }
const options = { regions: [{ id: 'r1', name: 'Mumbai', country_code: 'IN' }], price: { per_gb_hour: { amount: '0.0028', currency: 'INR' }, per_gb_month: { amount: '2.04', currency: 'INR' } } }

async function render(view: Component, path: string, data: [unknown[], unknown][]) {
  const errors: unknown[] = []
  vi.stubGlobal('localStorage', { getItem: () => 'cards', setItem: () => {}, removeItem: () => {} })
  const pinia = createPinia()
  setActivePinia(pinia)
  ;(useAuth() as unknown as { user: unknown }).user = { id: 'u1', permissions: [], current_organization: { id: 'o1', name: 'Globex', role: 'owner', permissions: ['resources.manage', 'resources.view'] }, organization_count: 1 }
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false, enabled: false } } })
  for (const [key, value] of data) queryClient.setQueryData(key, value)
  const router = createRouter({ history: createMemoryHistory(), routes: [
    { path: '/buckets/create', name: 'buckets.create', component: view },
    { path: '/buckets/:bucket/:tab?', name: 'buckets.show', component: view },
    { path: '/buckets', name: 'buckets.index', component: view },
    { path: '/:p(.*)*', name: 'any', component: { template: '<div />' } },
  ] })
  await router.push(path)
  const wrapper = mount(defineComponent({ render: () => h(TooltipProvider, () => h(view)) }), {
    global: { plugins: [pinia, router, [VueQueryPlugin, { queryClient }]], config: { errorHandler: (e: unknown) => { errors.push(e) } } },
  })
  await flushPromises()
  return { wrapper, errors, router }
}

describe('Object storage views', () => {
  it('lists buckets with what they hold and their access', async () => {
    const { wrapper, errors } = await render(BucketsView, '/buckets', [[['buckets', 'o1'], [bucket]]])
    expect(errors).toEqual([])
    expect(wrapper.text()).toContain('media-assets')
    expect(wrapper.text()).toContain('2.5 GB of 50 GB')
    expect(wrapper.text()).toContain('Public read')
    await wrapper.find('[aria-label="Delete media-assets"]').trigger('click')
    await flushPromises()
    expect(document.body.textContent).toContain('Type media-assets to confirm')
  })

  it('creates a bucket with its price per GB, warning when it is public', async () => {
    const { wrapper, errors } = await render(CreateBucketView, '/buckets/create', [[['bucket-options', 'o1'], options], [['onboarding', 'o1'], { ready_for_service: true }]])
    expect(errors).toEqual([])
    expect(wrapper.text()).toContain('₹0.0028/h')
    await wrapper.findAll('button').find((b) => b.text().startsWith('Public read'))!.trigger('click')
    expect(wrapper.text()).toContain("Anyone who knows an object's address can download it")
  })

  it('shows a bucket: connect, keys and S3 tools, settings and billing', async () => {
    const data: [unknown[], unknown][] = [[['bucket', 'o1', 'b1'], bucket], [['bucket-options', 'o1'], options]]
    const { wrapper, errors, router } = await render(BucketDetailView, '/buckets/b1', data)
    expect(errors).toEqual([])
    expect(wrapper.text()).toContain('https://s3.example.com')
    expect(wrapper.text()).toContain('Show keys')
    expect(wrapper.text()).toContain('aws --endpoint-url https://s3.example.com s3 ls s3://media-assets')
    expect(wrapper.text()).toContain('Keep the secret key private')
    expect(wrapper.find('[aria-label="Actions for media-assets"]').exists()).toBe(false)
    await wrapper.findAll('button').find((b) => b.text() === 'Delete')!.trigger('click')
    await flushPromises()
    expect(document.body.textContent).toContain('Only an empty bucket can be deleted')
    for (const [tab, text] of [['settings', 'Versioning'], ['billing', 'Since last invoice']]) {
      await router.push(`/buckets/b1/${tab}`)
      await flushPromises()
      expect(errors).toEqual([])
      expect(wrapper.text()).toContain(text)
    }
  })
})
