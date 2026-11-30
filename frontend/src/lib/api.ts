import axios, { AxiosError } from 'axios'

/**
 * The portal's HTTP client. Same origin as the API: Sanctum's session cookie authenticates, and the XSRF-TOKEN cookie
 * is sent back as the X-XSRF-TOKEN header on writes.
 */
export const api = axios.create({
  baseURL: '/',
  withCredentials: true,
  withXSRFToken: true,
  headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
})

/** Sanctum sets the CSRF cookie; call it once before the first write of a session. */
let csrfReady: Promise<unknown> | null = null
export function ensureCsrf(): Promise<unknown> {
  csrfReady ??= api.get('/sanctum/csrf-cookie').catch((error) => {
    csrfReady = null
    throw error
  })
  return csrfReady
}

export type FieldErrors = Record<string, string>

/** Laravel's 422 body → first message per field; null for any other error. */
export function fieldErrors(error: unknown): FieldErrors | null {
  if (!(error instanceof AxiosError) || error.response?.status !== 422) return null
  const errors = (error.response.data as { errors?: Record<string, string[]> }).errors ?? {}
  return Object.fromEntries(Object.entries(errors).map(([field, messages]) => [field, messages[0] ?? '']))
}

/** A message a person can read, for errors that are not field errors. */
export function errorMessage(error: unknown): string {
  if (error instanceof AxiosError) {
    if (error.response?.status === 429) return 'Too many attempts. Wait a minute and try again.'
    const message = (error.response?.data as { message?: string } | undefined)?.message
    if (message) return message
    if (!error.response) return "We couldn't reach the server. Check your connection and try again."
  }
  return 'Something went wrong. Please try again.'
}
