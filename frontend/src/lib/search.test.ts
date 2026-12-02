import { describe, expect, it } from 'vitest'

import { matches } from './search'

describe('matches', () => {
  it('finds every word in any field, ignoring case and empty fields', () => {
    expect(matches('', 'web-01')).toBe(true)
    expect(matches('WEB mum', 'web-01', null, 'Mumbai')).toBe(true)
    expect(matches('web pune', 'web-01', 'Mumbai')).toBe(false)
    expect(matches('10.1', 'db', undefined, '10.1.1.0/24')).toBe(true)
  })
})
