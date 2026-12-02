import { describe, expect, it } from 'vitest'

import { addAmounts, daysAt, fromPaise, paise, percentOf } from '@/lib/money'
import { formatMoney } from '@/lib/onboarding'

describe('formatMoney', () => {
  it('groups Indian-style and keeps two decimals', () => {
    expect(formatMoney('1255.6', 'INR')).toBe('₹1,255.60')
    expect(formatMoney('12345678.00', 'INR')).toBe('₹1,23,45,678.00')
    expect(formatMoney('1234567.5', 'USD')).toBe('$1,234,567.50')
  })

  it('never cuts a rate below one paisa', () => {
    expect(formatMoney('0.011', 'INR')).toBe('₹0.011')
    expect(formatMoney('0.4100', 'INR')).toBe('₹0.41')
  })
})

describe('addAmounts', () => {
  it('adds exactly, without float errors', () => {
    expect(addAmounts(['0.1', '0.2'])).toBe('0.30')
    expect(addAmounts(['18.88', '7.83', '19.53'])).toBe('46.24')
    expect(addAmounts(['0.011', '1.5'])).toBe('1.511')
    expect(addAmounts([])).toBe('0.00')
    expect(addAmounts(['-5.00', '2.25'])).toBe('-2.75')
  })
})

describe('paise helpers', () => {
  it('works in paise, never floats', () => {
    expect(paise('1864.03')).toBe(186403n)
    expect(paise('-25.6')).toBe(-2560n)
    expect(fromPaise(186403n)).toBe('1864.03')
    expect(fromPaise(-5n)).toBe('-0.05')
  })
  it('says how long a balance lasts and what share one amount is of another', () => {
    expect(daysAt('1864.03', '610.80')).toBe(3)
    expect(daysAt('100.00', '0.00')).toBeNull()
    expect(percentOf('5612.65', '15000.00')).toBe(37)
    expect(percentOf('1', null)).toBeNull()
  })
})
