import type { Role } from '@/stores/auth'

/** Role names and what each may do, as shown to people (the server enforces the same rules). */
export const roles: Record<Role, { label: string; can: string }> = {
  owner: { label: 'Owner', can: 'Everything, including handing over ownership' },
  admin: { label: 'Admin', can: 'Manage machines, members and settings' },
  billing: { label: 'Billing', can: 'Invoices, wallet, payments and billing details' },
  member: { label: 'Member', can: 'Create and manage machines; no billing access' },
}

export const assignableRoles: Role[] = ['admin', 'billing', 'member']
