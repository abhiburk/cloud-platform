/** An invitation opened while signed out, so sign-up and sign-in can bring the person back to it. */
const KEY = 'pending-invitation'

export const rememberPendingInvitation = (token: string): void => localStorage.setItem(KEY, token)
export const pendingInvitation = (): string | null => localStorage.getItem(KEY)
export const forgetPendingInvitation = (): void => localStorage.removeItem(KEY)
