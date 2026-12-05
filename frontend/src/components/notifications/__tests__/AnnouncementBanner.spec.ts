import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { createPinia, setActivePinia } from 'pinia'

import { api } from '@/lib/api'
import { useAuth } from '@/stores/auth'

import AnnouncementBanner, { type Announcement } from '../AnnouncementBanner.vue'

const maintenance: Announcement = { id: 'a1', version: 1, kind: 'maintenance', kind_label: 'Planned maintenance', title: 'Network maintenance in Mumbai',
  message: '<p>The console may be <strong>unavailable</strong>.</p>', starts_at: '2026-12-12T20:30:00Z', ends_at: '2026-12-12T22:30:00Z', in_progress: false, dismissible: true }
const incident: Announcement = { ...maintenance, id: 'a2', kind: 'incident', kind_label: 'Incident', title: 'Volumes slow in Mumbai', in_progress: true, dismissible: false }

describe('AnnouncementBanner', () => {
  it('shows staff\'s announcements with their details, and remembers a dismissal (not for an incident in progress)', async () => {
    const store = new Map<string, string>()
    vi.stubGlobal('localStorage', { getItem: (k: string) => store.get(k) ?? null, setItem: (k: string, v: string) => { store.set(k, v) },
      key: (i: number) => [...store.keys()][i] ?? null, get length() { return store.size } })
    const errors: unknown[] = []
    const pinia = createPinia()
    setActivePinia(pinia)
    ;(useAuth() as unknown as { user: unknown }).user = { id: 'u1', permissions: [], current_organization: { id: 'o1', name: 'Globex', role: 'owner', permissions: [] }, organization_count: 1 }
    const get = vi.spyOn(api, 'get').mockResolvedValue({ data: { data: [maintenance, incident] } })
    const wrapper = mount(AnnouncementBanner, { global: { plugins: [pinia, [VueQueryPlugin, { queryClient: new QueryClient() }]], config: { errorHandler: (e: unknown) => { errors.push(e) } } } })
    await flushPromises()
    expect(get).toHaveBeenCalledWith('/api/v1/organizations/o1/announcements')
    expect(wrapper.text()).toContain('Network maintenance in Mumbai')
    expect(wrapper.text()).toContain('In progress: Volumes slow in Mumbai')
    await wrapper.find('[data-announcement="a1"] button.underline').trigger('click')
    expect(wrapper.html()).toContain('<strong>unavailable</strong>')

    expect(wrapper.findAll('[aria-label="Dismiss"]')).toHaveLength(1)   // the incident can't be dismissed
    await wrapper.find('[aria-label="Dismiss"]').trigger('click')
    expect(wrapper.text()).not.toContain('Network maintenance in Mumbai')
    expect(localStorage.getItem('announcement:a1:1')).toBe('1')
    expect(errors).toEqual([])
  })
})
