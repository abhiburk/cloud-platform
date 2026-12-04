import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'

import { Button } from '@/components/ui/button'

describe('Button', () => {
  it('gives an icon-only button a tooltip with its name', () => {
    const icon = mount(Button, { props: { size: 'icon-sm', variant: 'danger-ghost' }, attrs: { 'aria-label': 'Delete web' }, slots: { default: '<svg />' } })
    const button = icon.find('button')
    expect(button.attributes('aria-label')).toBe('Delete web')
    expect(button.attributes('data-state')).toBe('closed')   // a tooltip trigger
  })

  it('leaves a button with a title, or with text, as it is', () => {
    expect(mount(Button, { props: { size: 'icon' }, attrs: { 'aria-label': 'Delete', title: 'Not now' } }).find('button').attributes('title')).toBe('Not now')
    expect(mount(Button, { props: { size: 'sm' }, slots: { default: 'Save' } }).find('button').attributes('data-state')).toBeUndefined()
  })
})
