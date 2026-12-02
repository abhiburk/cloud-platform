import { afterEach, describe, expect, it, vi } from 'vitest'

import { sinceText } from '@/lib/dates'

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
