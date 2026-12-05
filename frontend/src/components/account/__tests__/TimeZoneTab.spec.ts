import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

import { api } from '@/lib/api'
import { useAuth } from '@/stores/auth'
import { useSite } from '@/stores/site'

import TimeZoneTab from '../TimeZoneTab.vue'

describe('TimeZoneTab', () => {
  it('offers the email language only when the operator offers more than English, and saves it', async () => {
    const pinia = createPinia()
    setActivePinia(pinia)
    ;(useAuth() as unknown as { user: unknown }).user = { id: 'u1', timezone: null, locale: 'en', permissions: [] }
    vi.spyOn(api, 'get').mockResolvedValue({ data: { data: { id: 'u1', timezone: null, locale: 'hi', permissions: [] } } })
    const patch = vi.spyOn(api, 'patch').mockResolvedValue({ data: {} })
    const english = mount(TimeZoneTab, { global: { plugins: [pinia] } })
    expect(english.find('#locale').exists()).toBe(false)

    useSite().languages = [{ code: 'en', name: 'English' }, { code: 'hi', name: 'Hindi' }]
    const wrapper = mount(TimeZoneTab, { global: { plugins: [pinia] } })
    expect(wrapper.text()).toContain('Time zone and language')
    await wrapper.find('#locale').setValue('hi')
    await wrapper.find('form').trigger('submit')
    await flushPromises()
    expect(patch).toHaveBeenCalledWith('/api/v1/me', { timezone: null, locale: 'hi' })
  })
})
