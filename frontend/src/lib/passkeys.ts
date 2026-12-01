import { api } from '@/lib/api'

/** WebAuthn through the browser's own JSON helpers (no library): Laravel Passkeys sends and takes the standard JSON forms. */
type PKC = typeof PublicKeyCredential & {
  parseCreationOptionsFromJSON?: (o: unknown) => PublicKeyCredentialCreationOptions
  parseRequestOptionsFromJSON?: (o: unknown) => PublicKeyCredentialRequestOptions
}
const pkc = (): PKC | null => (typeof window !== 'undefined' && 'PublicKeyCredential' in window ? (window.PublicKeyCredential as PKC) : null)

/** This browser can make and use passkeys. */
export const passkeysSupported = (): boolean => !!pkc()?.parseCreationOptionsFromJSON && !!pkc()?.parseRequestOptionsFromJSON

const json = (c: Credential | null) => (c as (PublicKeyCredential & { toJSON(): unknown }) | null)?.toJSON()

/** Registers a passkey for the signed-in user (Fortify may first ask for the password: HTTP 423). */
export async function addPasskey(name: string): Promise<void> {
  const { options } = (await api.get<{ options: unknown }>('/auth/user/passkeys/options')).data
  const credential = await navigator.credentials.create({ publicKey: pkc()!.parseCreationOptionsFromJSON!(options) })
  await api.post('/auth/user/passkeys', { name, credential: json(credential) })
}

/** Signs in with a passkey on this device. */
export async function signInWithPasskey(): Promise<void> {
  const { options } = (await api.get<{ options: unknown }>('/auth/passkeys/login/options')).data
  const credential = await navigator.credentials.get({ publicKey: pkc()!.parseRequestOptionsFromJSON!(options) })
  await api.post('/auth/passkeys/login', { credential: json(credential), remember: true })
}

export interface Passkey { id: string; name: string; created_at: string | null; last_used_at: string | null }
export const passkeysApi = {
  list: async () => (await api.get<{ data: Passkey[] }>('/api/v1/me/passkeys')).data.data,
  remove: async (id: string) => { await api.delete(`/auth/user/passkeys/${id}`) },
}

export interface SignedInSession { id: string; current: boolean; ip: string | null; device: string; last_active_at: string }
export const sessionsApi = {
  list: async () => (await api.get<{ data: SignedInSession[] }>('/api/v1/me/sessions')).data.data,
  signOut: async (id: string | 'others') => { await api.delete(`/api/v1/me/sessions/${id}`) },
}
