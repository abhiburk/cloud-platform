import { describe, expect, it } from 'vitest'

import { periodText } from '@/lib/dates'

describe('periodText', () => {
  it("shows CloudBill's dates when given (the last day covered, the account's time zone)", () => {
    expect(periodText({ start: '2026-12-04T08:08:00Z', end: '2027-01-04T08:08:00Z', start_date: '2026-12-04', end_date: '2027-01-03' })).toBe('4 Dec 2026 – 3 Jan 2027')
    expect(periodText({ start: '2026-10-31T18:30:00Z', end: '2026-11-30T18:30:00Z', start_date: '2026-11-01', end_date: '2026-11-30' })).toBe('1 Nov – 30 Nov 2026')
  })
  it('falls back to the instants without them', () => {
    expect(periodText({ start: '2026-11-01T00:00:00Z', end: '2026-12-01T00:00:00Z' }, 'UTC')).toBe('1 Nov – 30 Nov 2026')
  })
})
