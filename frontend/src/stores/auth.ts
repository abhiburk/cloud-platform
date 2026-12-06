import { signInWithPasskey as passkeySignIn } from '@/lib/passkeys'
import { defineStore } from 'pinia'
import { computed, ref } from 'vue'

import { api, ensureCsrf } from '@/lib/api'

export type Role = 'owner' | 'admin' | 'billing' | 'member'

export interface Organization {
  id: string
  name: string
  /** The organization's account number, e.g. JC-482913. */
  account_number: string | null
  /** Set while it is being closed: when it closes (the owner can cancel until then). */
  closes_at: string | null
  role: Role
  permissions: string[]
  created_at: string
}

export interface User {
  id: string
  name: string
  email: string
  email_verified: boolean
  country_code: string | null
  mobile: string | null
  /** Null: dates show in the browser's time zone. */
  timezone: string | null
  /** The language of their emails (English unless another offered one is chosen). */
  locale?: string
  avatar_url: string | null
  /** Small portal preferences that follow the user to every device. */
  preferences: { hide_getting_started?: boolean; product_news?: boolean }
  two_factor_enabled: boolean
  /** Our staff signed in as this person (support); the portal shows a banner. */
  impersonated_by?: { name: string } | null
  current_organization: Organization | null
  organization_count: number
  /** Cloud services offered now: the portal hides what isn't. */
  offered_services?: string[]
  /** New versions of legal documents to accept before going on. */
  pending_legal: { id: string; kind: string; slug: string; title: string; version: string }[]
}

export interface SignUpInput {
  /** The robot check's token, when one is in use (admin → Settings → Captcha). */
  captcha_token?: string | null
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
  const organization = computed(() => user.value?.current_organization ?? null)
  /** Whether the user's role in the current organization allows this (e.g. 'members.manage'). */
  const can = (permission: string): boolean => organization.value?.permissions.includes(permission) ?? false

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
  async function signIn(email: string, password: string, remember: boolean, captchaToken?: string | null): Promise<boolean> {
    await ensureCsrf()
    const { data } = await api.post<{ two_factor: boolean }>('/auth/login', { email, password, remember, captcha_token: captchaToken ?? undefined })
    if (data.two_factor) return true
    await fetchUser()
    return false
  }

  /** Signs in with a passkey (no password and no code: the device itself is the second factor). */
  async function signInWithPasskey(): Promise<void> {
    await ensureCsrf()
    await passkeySignIn()
    await fetchUser()
  }

  async function confirmTwoFactor(input: { code: string } | { recovery_code: string }): Promise<void> {
    await api.post('/auth/two-factor-challenge', input)
    await fetchUser()
  }

  async function signUp(input: SignUpInput): Promise<void> {
    await ensureCsrf()
    // The browser's time zone becomes the profile's; it can be changed later.
    await api.post('/auth/register', { ...input, timezone: Intl.DateTimeFormat().resolvedOptions().timeZone })
    await fetchUser()
  }

  async function signOut(): Promise<void> {
    await api.post('/auth/logout')
    user.value = null
  }

  const resendVerification = () => api.post('/auth/email/verification-notification')
  const requestPasswordReset = async (email: string, captchaToken?: string | null) => {
    await ensureCsrf()
    await api.post('/auth/forgot-password', { email, captcha_token: captchaToken ?? undefined })
  }
  const resetPassword = async (input: { token: string; email: string; password: string; password_confirmation: string }) => {
    await ensureCsrf()
    await api.post('/auth/reset-password', input)
  }

  async function createOrganization(name: string): Promise<Organization> {
    const created = (await api.post<{ data: Organization }>('/api/v1/organizations', { name })).data.data
    await fetchUser()
    return created
  }

  async function switchOrganization(id: string): Promise<void> {
    await api.post(`/api/v1/organizations/${id}/switch`)
    await fetchUser()
  }

  return { user, loaded, signedIn, organization, can, createOrganization, switchOrganization, fetchUser, signIn, signInWithPasskey, confirmTwoFactor, signUp, signOut, resendVerification, requestPasswordReset, resetPassword }
})
