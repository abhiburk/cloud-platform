import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'

import { supportApi, type Ticket } from '@/lib/support'

import TicketConversation from '../TicketConversation.vue'

describe('TicketConversation', () => {
  it('shows staff replies formatted and the customer\'s words as plain text', async () => {
    const errors: unknown[] = []
    const pinia = createPinia()
    setActivePinia(pinia)
    const ticket = {
      id: 't1', reference: 'T-1', subject: 'Website down', category: 'machines', priority: 'high', status: 'open', created_at: '2026-12-10T10:00:00Z', updated_at: '2026-12-10T10:00:00Z',
      respond_by: null, first_response_at: null, target: null, machine: null, reference_text: null,
      messages: [
        { id: 'm1', from: 'customer', author: 'Priya', body: 'It times out **badly**.', body_html: null, created_at: '2026-12-10T10:00:00Z', attachments: [] },
        { id: 'm2', from: 'staff', author: 'Asha', body: '- run **this**', body_html: '<ul><li>run <strong>this</strong></li></ul>', created_at: '2026-12-10T10:05:00Z', attachments: [] },
      ],
    } as unknown as Ticket
    vi.spyOn(supportApi, 'ticket').mockResolvedValue(ticket)
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:p(.*)*', component: { template: '<div />' } }] })
    const wrapper = mount(TicketConversation, { props: { org: 'o1', id: 't1' },
      global: { plugins: [pinia, router, [VueQueryPlugin, { queryClient: new QueryClient() }]], config: { errorHandler: (e: unknown) => { errors.push(e) } } } })
    await flushPromises()
    expect(errors).toEqual([])
    expect(wrapper.find('[data-formatted]').html()).toContain('<strong>this</strong>')
    expect(wrapper.text()).toContain('It times out **badly**.')   // plain, as typed
  })
})
