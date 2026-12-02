import { afterEach, describe, expect, it, vi } from 'vitest'

import { daysOverdue, sinceText } from '@/lib/dates'

describe('sinceText', () => {
  afterEach(() => vi.useRealTimers())
  it('says how long ago in the largest unit reached', () => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-12-02T12:00:00Z'))
    expect(sinceText('2026-12-02T11:59:30Z')).toBe('just now')
    expect(sinceText('2026-12-02T09:00:00Z')).toBe('3 hours ago')
    expect(sinceText('2026-11-29T12:00:00Z')).toBe('3 days ago')
    expect(sinceText('2026-11-18T12:00:00Z')).toBe('2 weeks ago')
    expect(sinceText('2026-09-01T12:00:00Z')).toBe('3 months ago')
    expect(sinceText('2025-11-01T12:00:00Z')).toBe('last year')
    expect(sinceText(null)).toBe('')
  })
})

describe('daysOverdue', () => {
  it('counts from the end of the due date in the account time zone', () => {
    // 16 Dec 18:00 UTC is still 16 Dec in Kolkata until 18:30 UTC.
    expect(daysOverdue('2026-12-16', 'Asia/Kolkata', new Date('2026-12-16T18:00:00Z'))).toBe(0)
    expect(daysOverdue('2026-12-16', 'Asia/Kolkata', new Date('2026-12-16T18:31:00Z'))).toBe(1)
    expect(daysOverdue('2026-12-16', 'Asia/Kolkata', new Date('2026-12-26T00:00:00Z'))).toBe(10)
    expect(daysOverdue('2026-12-16', 'UTC', new Date('2026-12-10T00:00:00Z'))).toBe(0)
    expect(daysOverdue(null, 'UTC')).toBe(0)
  })
})
