import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { defineComponent, h, ref } from 'vue'
import ConfirmDialog from '../ConfirmDialog.vue'

describe('ConfirmDialog', () => {
  it('confirms before closing, so a caller that clears its pending action on close still runs it', async () => {
    const ran: string[] = []
    const pending = ref<(() => void) | null>(() => ran.push('deleted'))
    const Host = defineComponent(() => () =>
      h(ConfirmDialog, {
        open: pending.value !== null, title: 'Delete?', description: 'Gone for good.', confirm: 'Delete',
        'onUpdate:open': (o: boolean) => { if (!o) pending.value = null },
        onConfirmed: () => pending.value?.(),
      }))
    mount(Host, { attachTo: document.body })
    await new Promise((r) => setTimeout(r))
    const button = [...document.body.querySelectorAll('button')].find((b) => b.textContent?.trim() === 'Delete')
    button!.click()
    await new Promise((r) => setTimeout(r))
    expect(ran).toEqual(['deleted'])
    expect(pending.value).toBeNull()
  })
})
