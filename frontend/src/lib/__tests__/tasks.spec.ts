import { describe, expect, it } from 'vitest'

import { resultText } from '@/lib/tasks'

describe('resultText', () => {
  it('says what was done, or what could not be', () => {
    expect(resultText('Creating volume data-1', true)).toBe('Created volume data-1 successfully.')
    expect(resultText('Deleting volume data-1', false)).toBe("Couldn't delete volume data-1.")
    expect(resultText('Turning on remote access VPN', true)).toBe('Turned on remote access VPN successfully.')
    expect(resultText('Detaching the ISO from web-1', false)).toBe("Couldn't detach the ISO from web-1.")
  })

  it('falls back for labels it has no verb for', () => {
    expect(resultText('Something else', true)).toBe('Something else: done.')
  })
})
