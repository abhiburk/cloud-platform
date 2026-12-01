import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import { defineComponent, h, nextTick } from 'vue'

import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'

/** A select whose options come from a list, opened, so its content renders into the document. */
const render = (items: string[], empty?: string) => mount(defineComponent({
  setup: () => () => h(Select, { defaultOpen: true }, () => [
    h(SelectTrigger, () => h(SelectValue, { placeholder: 'Choose' })),
    h(SelectContent, empty ? { empty } : {}, () => items.map((i) => h(SelectItem, { key: i, value: i }, () => i))),
  ]),
}), { attachTo: document.body })

describe('SelectContent', () => {
  it('says there is nothing to choose instead of an empty box', async () => {
    const wrapper = render([], 'No SSH keys yet')
    await nextTick()
    expect(document.body.querySelector('[data-slot="select-empty"]')?.textContent).toBe('No SSH keys yet')
    wrapper.unmount()
  })

  it('shows the options when there are some', async () => {
    const wrapper = render(['a', 'b'])
    await nextTick()
    expect(document.body.querySelector('[data-slot="select-empty"]')).toBeNull()
    expect(document.body.textContent).toContain('b')
    wrapper.unmount()
  })
})
