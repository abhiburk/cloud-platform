import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { createPinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'

import CreateTemplateDialog from '../CreateTemplateDialog.vue'
import RegisterImageDialog from '../RegisterImageDialog.vue'

const plugins = () => [createPinia(), createRouter({ history: createMemoryHistory(), routes: [{ path: '/:p(.*)*', component: { template: '<div />' } }] }),
  [VueQueryPlugin, { queryClient: new QueryClient({ defaultOptions: { queries: { retry: false } } }) }] as const]

describe('image dialogs', () => {
  // Opened, they show the storage price block (rendered without setup errors).
  it.each([
    ['register', RegisterImageDialog, { org: 'o1', kind: 'template', source: 'url', formats: ['QCOW2'] }],
    ['from a disk', CreateTemplateDialog, { org: 'o1', from: 'snapshot', source: { id: 's1', name: 'web', region_id: 'r1', size_gb: 40 } }],
  ])('%s opens with its price', async (_, component, props) => {
    const errors: unknown[] = []
    mount(component as never, { props: { ...props, open: true } as never, attachTo: document.body, global: { plugins: plugins() as never, config: { errorHandler: (e: unknown) => { errors.push(e) } } } })
    await new Promise((r) => setTimeout(r))
    expect(errors).toEqual([])
    expect(document.body.textContent).toContain('Price')
    document.body.innerHTML = ''
  })
})
