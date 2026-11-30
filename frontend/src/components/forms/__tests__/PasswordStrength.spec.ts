import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'

import PasswordStrength from '../PasswordStrength.vue'

const label = (password: string) => mount(PasswordStrength, { props: { password } }).find('[aria-live]').text()

describe('PasswordStrength', () => {
  it('rates by length first, then variety', () => {
    expect(label('')).toBe('')
    expect(label('short1!')).toBe('Too short')
    expect(label('abcdefghijkl')).toBe('Fair')
    expect(label('correct horse 2')).toBe('Good')
    expect(label('Correct-Horse-Battery-9')).toBe('Strong')
  })
})
