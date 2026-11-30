import { api } from '@/lib/api'
import type { Money } from '@/lib/onboarding'

/** A CloudBill price for one unit, plus CloudBill's monthly figure (730 hours for hourly prices). Excludes tax. */
export interface Price { unit: string; amount: Money; monthly: Money | null; excludes_tax: boolean }

export interface Catalog {
  currency: string | null
  prices_available: boolean
  regions: { id: string; code: string; name: string; location: string | null }[]
  images: { name: string; os_family: string; min_disk_gb: number; regions: { region_id: string; image_id: string }[] }[]
  sizes: { id: string; code: string; name: string; cpu: number; memory_mb: number; disk_gb: number; price: Price }[]
  extras: { code: string; name: string; description: string | null; price: Price }[]
}

export type MachineStatus = 'provisioning' | 'running' | 'starting' | 'stopping' | 'stopped' | 'rebooting' | 'destroying' | 'destroyed' | 'failed'

export interface Machine {
  id: string
  name: string
  status: MachineStatus
  busy: boolean
  pending_operation: string | null
  failure_message: string | null
  region: { id: string; code: string; name: string; location: string | null }
  image: { id: string; name: string; os_family: string }
  size: { id: string; code: string; name: string; cpu: number; memory_mb: number; disk_gb: number }
  public_ipv4: boolean
  public_ip: string | null
  private_ip: string | null
  ssh_key_name: string | null
  price: Price | null
  created_at: string
  running_since: string | null
  destroyed_at: string | null
  events: { action: string; outcome: string; message: string | null; user: string | null; at: string }[] | null
}

export interface Limits { max_machines: number; max_vcpus: number; machines: number; vcpus: number }
export interface SshKey { id: string; name: string; type: string; fingerprint: string; created_at: string }

const base = (org: string) => `/api/v1/organizations/${org}`

export const computeApi = {
  catalog: async (org: string) => (await api.get<{ data: Catalog }>(`${base(org)}/catalog`)).data.data,
  machines: async (org: string) => (await api.get<{ data: Machine[]; limits: Limits }>(`${base(org)}/machines`)).data,
  machine: async (org: string, id: string) => (await api.get<{ data: Machine }>(`${base(org)}/machines/${id}`)).data.data,
  create: async (org: string, body: unknown) => (await api.post<{ data: Machine }>(`${base(org)}/machines`, body)).data.data,
  act: async (org: string, id: string, action: 'start' | 'stop' | 'reboot') => (await api.post<{ data: Machine }>(`${base(org)}/machines/${id}/${action}`)).data.data,
  destroy: async (org: string, id: string, confirmName: string) => (await api.delete<{ data: Machine }>(`${base(org)}/machines/${id}`, { data: { confirm_name: confirmName } })).data.data,
  estimate: async (org: string, sizeId: string, publicIpv4: boolean) =>
    (await api.post<{ data: { monthly_total: Money | null; hours: number } }>(`${base(org)}/machines/estimate`, { size_id: sizeId, public_ipv4: publicIpv4 })).data.data,
  sshKeys: async (org: string) => (await api.get<{ data: SshKey[] }>(`${base(org)}/ssh-keys`)).data.data,
  addSshKey: async (org: string, name: string, publicKey: string) => (await api.post<{ data: SshKey }>(`${base(org)}/ssh-keys`, { name, public_key: publicKey })).data.data,
  deleteSshKey: async (org: string, id: string) => { await api.delete(`${base(org)}/ssh-keys/${id}`) },
}

export const memory = (mb: number) => `${Number.isInteger(mb / 1024) ? mb / 1024 : (mb / 1024).toFixed(1)} GB`

export const statusLabel: Record<MachineStatus, string> = {
  provisioning: 'Creating', running: 'Running', starting: 'Starting', stopping: 'Stopping', stopped: 'Stopped',
  rebooting: 'Rebooting', destroying: 'Destroying', destroyed: 'Destroyed', failed: 'Failed',
}

/** Badge colours by status (theme tokens only). */
export const statusClass = (status: MachineStatus) => ({
  running: 'bg-success text-success-foreground',
  stopped: 'bg-muted text-muted-foreground',
  failed: 'bg-destructive/10 text-destructive',
  destroyed: 'bg-muted text-muted-foreground',
}[status as string] ?? 'bg-warning text-warning-foreground')
