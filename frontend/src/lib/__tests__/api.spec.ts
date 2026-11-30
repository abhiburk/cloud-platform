import { AxiosError, AxiosHeaders } from 'axios'
import { describe, expect, it } from 'vitest'

import { errorMessage, fieldErrors } from '../api'

function axiosError(status: number | null, data: unknown = {}): AxiosError {
  const config = { headers: new AxiosHeaders() }
  return new AxiosError('failed', 'ERR', config, null, status === null ? undefined : { status, data, statusText: '', headers: {}, config })
}

describe('API error helpers', () => {
  it('turns a Laravel 422 into the first message per field', () => {
    expect(fieldErrors(axiosError(422, { errors: { mobile: ['Enter the mobile number with its country code.', 'Second'], terms: ['Accept the terms.'] } })))
      .toEqual({ mobile: 'Enter the mobile number with its country code.', terms: 'Accept the terms.' })
    expect(fieldErrors(axiosError(500))).toBeNull()
  })

  it('gives readable messages for throttling, server messages and no connection', () => {
    expect(errorMessage(axiosError(429))).toBe('Too many attempts. Wait a minute and try again.')
    expect(errorMessage(axiosError(403, { message: 'Your email address is not verified.' }))).toBe('Your email address is not verified.')
    expect(errorMessage(axiosError(null))).toBe("We couldn't reach the server. Check your connection and try again.")
  })
})
