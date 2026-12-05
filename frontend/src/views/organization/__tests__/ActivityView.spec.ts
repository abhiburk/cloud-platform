import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { createPinia, setActivePinia } from 'pinia'

import { api } from '@/lib/api'
import { useAuth } from '@/stores/auth'

import ActivityView from '../ActivityView.vue'

describe('ActivityView', () => {
  it('lists who did what, with what changed, for owners and admins', async () => {
    const errors: unknown[] = []
    const pinia = createPinia()
    setActivePinia(pinia)
    ;(useAuth() as unknown as { user: unknown }).user = { id: 'u1', permissions: [], organization_count: 1,
      current_organization: { id: 'o1', name: 'Globex', role: 'owner', permissions: ['members.manage'] } }
    vi.spyOn(api, 'get').mockResolvedValue({ data: { next_cursor: null, types: ['project'], data: [
      { id: 'a2', at: '2026-12-10T10:05:00Z', actor_type: 'user', actor: 'Asha', action: 'changed', type: 'project', item: 'Web shop', changes: { name: ['Website', 'Web shop'] }, ip: '203.0.113.7' },
      { id: 'a1', at: '2026-12-10T10:00:00Z', actor_type: 'token', actor: 'Asha (API token “CI”)', action: 'created', type: 'project', item: 'Website', changes: {}, ip: null },
    ] } })
    const wrapper = mount(ActivityView, { global: { plugins: [pinia, [VueQueryPlugin, { queryClient: new QueryClient() }]], config: { errorHandler: (e: unknown) => { errors.push(e) } } } })
    await flushPromises()
    expect(errors).toEqual([])
    expect(wrapper.text()).toContain('Who did what in Globex')
    expect(wrapper.find('[data-activity="a2"]').text()).toContain('changed project Web shop')
    expect(wrapper.find('[data-activity="a2"]').text()).toContain('name: Website → Web shop')
    expect(wrapper.text()).toContain('Asha (API token “CI”)')
  })
})
