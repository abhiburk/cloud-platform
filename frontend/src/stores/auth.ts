import { defineStore } from 'pinia'
import { computed, ref } from 'vue'

import { api, ensureCsrf } from '@/lib/api'

export interface User {
  id: string
  name: string
  email: string
  email_verified: boolean
  country_code: string | null
  mobile: string | null
  two_factor_enabled: boolean
}

export interface SignUpInput {
  name: string
  email: string
  password: string
  password_confirmation: string
  country_code: string
  mobile: string | null
  terms: boolean
}

/** Who is signed in, and the Fortify calls that change it (all under /auth, JSON). */
export const useAuth = defineStore('auth', () => {
  const user = ref<User | null>(null)
  const loaded = ref(false)
  const signedIn = computed(() => user.value !== null)

  async function fetchUser(): Promise<User | null> {
    try {
      user.value = (await api.get<{ data: User }>('/api/v1/me')).data.data
    } catch {
      user.value = null
    }
    loaded.value = true
    return user.value
  }

  /** @returns true when the account also needs its two-step code */
  async function signIn(email: string, password: string, remember: boolean): Promise<boolean> {
    await ensureCsrf()
    const { data } = await api.post<{ two_factor: boolean }>('/auth/login', { email, password, remember })
    if (data.two_factor) return true
    await fetchUser()
    return false
  }

  async function confirmTwoFactor(input: { code: string } | { recovery_code: string }): Promise<void> {
    await api.post('/auth/two-factor-challenge', input)
    await fetchUser()
  }

  async function signUp(input: SignUpInput): Promise<void> {
    await ensureCsrf()
    await api.post('/auth/register', input)
    await fetchUser()
  }

  async function signOut(): Promise<void> {
    await api.post('/auth/logout')
    user.value = null
  }

  const resendVerification = () => api.post('/auth/email/verification-notification')
  const requestPasswordReset = async (email: string) => {
    await ensureCsrf()
    await api.post('/auth/forgot-password', { email })
  }
  const resetPassword = async (input: { token: string; email: string; password: string; password_confirmation: string }) => {
    await ensureCsrf()
    await api.post('/auth/reset-password', input)
  }

  return { user, loaded, signedIn, fetchUser, signIn, confirmTwoFactor, signUp, signOut, resendVerification, requestPasswordReset, resetPassword }
})
