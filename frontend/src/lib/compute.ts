import { multiplyAmount } from '@/lib/money'
import { api } from '@/lib/api'
import { formatMoney, type Money } from '@/lib/onboarding'

/** A CloudBill price for one unit, plus CloudBill's monthly figure (730 hours for hourly prices). Excludes tax. */
/** How one signs in to machines from an image: its template's settings (staff's, else its OS family's defaults). */
export interface ImageAccess {
  protocol: 'ssh' | 'rdp'
  port: number
  username: string
  /** A password is set at creation and shown once. */
  password: boolean
  password_reset: boolean
  /** An SSH key can be given (the cloud's key pair or the startup script). */
  ssh_key: boolean
  startup_script: boolean
  os_version: string | null
  /** The cloud can put another SSH key on it (CloudStack key pairs). */
  ssh_key_resettable?: boolean
}

export interface Price { unit: string; amount: Money; monthly: Money | null; excludes_tax: boolean }

/** hourly, or one of CloudBill's recurring cycles: monthly, annual, semiannual… (catalog.billing_cycles). */
export type BillingCycle = string

/** One page of a resource list: the filter shown, and how many records each filter holds (the tab counts). */
export interface ListMeta { page: number; per_page: number; total: number; last_page: number; status: string; counts: Record<string, number> }
export interface ListQuery { page?: number; per_page?: number; status?: string; project_id?: string }
/** For pickers (choose a machine, a network): every live one, up to 100. */
export const ALL_LIVE: ListQuery = { per_page: 100, status: 'live' }
/** A price per billing cycle (keys: hourly, monthly, annual, and any other cycle on offer). */
export type CyclePrices = Record<string, Price | null | undefined>

/** A machine add-on on offer: works at once (`automatic`), or staff set it up first and bill it from then. */
export interface CatalogAddon { code: string; name: string; description: string | null; details: string | null; per: 'machine' | 'vcpu' | 'gb'; delivery: 'automatic' | 'staff'; os_family: 'linux' | 'windows' | null; prices: CyclePrices }
/** An add-on on a machine: `pending` while staff set it up (not billed yet). */
export interface MachineAddon { id: string; code: string; name: string; status: 'pending' | 'active'; per: 'machine' | 'vcpu' | 'gb'; note: string | null; delivered_at: string | null; created_at: string }

/** An account service on offer (support plan, managed service). */
export interface CatalogService { code: string; name: string; description: string | null; details: string | null; group: string | null; delivery: 'automatic' | 'staff'; prices: CyclePrices }

export interface Catalog {
  currency: string | null
  prices_available: boolean
  billing_cycles: CycleInfo[]
  regions: { id: string; code: string; name: string; location: string | null; country_code: string | null; icon_url?: string | null }[]
  /** `per`: the price is per machine, or per vCPU (billed × the machine's vCPUs). Prices per cycle of the machine. */
  /** OS family › OS (os_name) › version (docs/ADMIN_PLAN.md S3c). */
  images: { name: string; os_family: string; os_name: string; os_version: string | null; icon_url: string | null; min_disk_gb: number; access: ImageAccess; licence: { code: string; name: string; per: 'machine' | 'vcpu'; prices: CyclePrices } | null; regions: { region_id: string; image_id: string }[] }[]
  /** `paid_monthly`: CloudBill's rules for paying its yearly price monthly (null: not offered). */
  /** region_ids: the regions where the plan has a compute offering. */
  /** A custom plan: `prices` are per vCPU, `custom.memory_prices` per GB of memory (docs/CUSTOM_COMPUTE.md). */
  sizes: { id: string; code: string; name: string; cpu: number; memory_mb: number; disk_gb: number; region_ids: string[]; prices: CyclePrices; price: Price; paid_monthly: PaidMonthlyByCycle | null; custom?: CustomPlan | null }[]
  extras: { code: string; name: string; description: string | null; per: 'machine' | 'vcpu'; prices: CyclePrices }[]
  /** Machine add-ons (docs/ADDONS.md): price per machine, vCPU or GB of boot disk, for each machine cycle. */
  addons: CatalogAddon[]
  /** Account services (docs/ADDONS.md §2): monthly and yearly prices; one per `group` at a time (support plans). */
  services: CatalogService[]
  /** One-time services (docs/ADDONS.md §3): the price of one (an hour, a machine migrated…), charged once the work is done. */
  one_time: { code: string; name: string; description: string | null; details: string | null; price: Price }[]
  /** kind: isolated (own router), l2 (no router), shared (staff's network, free to join) or vpc (docs/NETWORKING.md). */
  network_offerings: { id: string; code: string; name: string; description: string | null; kind: 'isolated' | 'l2' | 'shared' | 'vpc'; /** Not billed (staff made the type free, or a shared network). */ free?: boolean; services: string[]; egress_default_allow: boolean; prices: CyclePrices; paid_monthly: PaidMonthlyByCycle | null; region_ids: string[] }[]
  /** Disks: price per GB for each cycle; a size with disk_gb 0 takes a boot disk of the customer's size. */
  /** Storage classes for volumes (SSD, HDD…), per GB, in the regions with a disk offering for them. */
  storage_classes: { id: string; code: string; name: string; description: string | null; prices: CyclePrices; paid_monthly: PaidMonthlyByCycle | null; region_ids: string[]
    /** Its plans: fixed sizes, in the regions with an offering for them (priced as the class per GB). */
    plans: { id: string; name: string; size_gb: number; region_ids: string[] }[] }[]
  disk: { name: string; prices: CyclePrices; paid_monthly: PaidMonthlyByCycle | null; min_boot_gb: number; min_gb: number; max_gb: number; max_volumes_with_machine: number } | null
}

/** Staff's rules for "Yearly, paid monthly" (null: not offered). */
/** A billing option: months per period (null: hourly, days, weeks); payable_monthly: a long term that can be paid in monthly instalments. */
export interface CycleInfo { code: BillingCycle; label: string; unit: string; months?: number | null; payable_monthly?: boolean }
/** Paying a long term monthly, by cycle (where CloudBill has a commitment for it). */
export type PaidMonthlyByCycle = Record<string, PaidMonthlyRules>
export interface PaidMonthlyRules { downgrade: 'keep_commitment' | 'term_end' | 'reduce'; early_termination: 'none' | 'remaining_installments' | 'percent_of_remaining'; early_termination_percent: string | null }
/** Yearly, paid monthly: the first instalment, the year's total, how many, and what is charged now (first instalments plus any monthly part). */
export interface Instalments { first: Money; total: Money; count: number; now?: Money }
/** What a resize does to a year paid monthly (CloudBill's preview): the machine's instalment and year before and after, and whether it can happen now. */
export interface ResizePreview {
  committed: boolean
  direction?: 'up' | 'down' | 'same'
  rule?: 'keep_commitment' | 'term_end' | 'reduce' | null
  until?: string | null
  allowed_now?: boolean
  before?: { instalment: Money | null; total: Money | null }
  after?: { instalment: Money | null; total: Money | null } | null
}
/** A coupon code checked against an order (CloudBill's engine): what it takes off now; `applies` false when its rules leave this order out. */
export interface CouponPreview { code: string; name: string; kind: 'percentage' | 'fixed_amount'; percent_off: string | null; duration: 'once' | 'repeating' | 'forever'; duration_periods: number | null; discount: Money; applies: boolean }
/** What redeeming the code at order time did (null without a code). */
export type CouponOutcome = { applied: true; name: string } | { applied: false; message: string } | null
export interface Estimate { billing_cycle: BillingCycle; period: string; hours: number | null; total: Money | null; wallet_covers: boolean | null; instalments?: Instalments | null; paid_monthly?: PaidMonthlyByCycle | null; coupon?: CouponPreview | null; total_after_coupon?: Money | null }

/** What leaving a term paid monthly early costs, in words. */
export function earlyTerminationText(rules: PaidMonthlyRules | null | undefined): string {
  if (!rules || rules.early_termination === 'none') return 'Deleting before the term ends costs nothing more.'
  return rules.early_termination === 'percent_of_remaining' ? `Deleting before the term ends costs ${rules.early_termination_percent}% of the remaining instalments.` : 'Deleting before the term ends costs the remaining instalments.'
}

// Cycle names: the standard ones, then CloudBill's others as the catalogue lists them (rememberCycles); else the code.
const cycleNames: Record<string, string> = { hourly: 'Hourly', monthly: 'Monthly', annual: 'Yearly' }
const cycleUnits: Record<string, string> = { hourly: 'hour', monthly: 'month', annual: 'year' }
const cycleMonthCounts: Record<string, number | null> = { hourly: null, monthly: 1, annual: 12 }
export function rememberCycles(cycles: CycleInfo[]): void {
  for (const c of cycles) { cycleNames[c.code] = c.label; cycleUnits[c.code] = c.unit; cycleMonthCounts[c.code] = c.months ?? null }
}
/** Whole months in one period of a cycle (null: hourly, days, weeks). */
export const cycleMonths = (code: BillingCycle): number | null => cycleMonthCounts[code] ?? null
/** One period of a cycle: hour, month, year, "6 months"… */
export const cycleUnit = (code: BillingCycle): string => cycleUnits[code] ?? 'month'
export const cycleLabel = (code: BillingCycle): string => cycleNames[code] ?? code
/** Price units, short: h, mo, yr, and "6 mo", "3 yr" for longer periods. */
const shortUnits: Record<string, string> = { hour: 'h', month: 'mo', year: 'yr', week: 'wk', day: 'd' }
export const unitShort = (unit: string): string => shortUnits[unit] ?? unit.replace(/^(\d+) (hour|day|week|month|year)s$/, (_m, n: string, u: string) => `${n} ${shortUnits[u] ?? u}`)
/** "Yearly, paid monthly", "Every 3 years, paid monthly". */
export const paidMonthlyLabel = (cycle: BillingCycle) => `${cycleLabel(cycle)}, paid monthly`

export type MachineStatus = 'provisioning' | 'running' | 'starting' | 'stopping' | 'stopped' | 'rebooting' | 'destroying' | 'destroyed' | 'failed' | 'resizing'

/** A machine's marketplace app, with its notes filled in for this machine. */
export interface MachineApp {
  id: string
  slug: string
  name: string
  logo_url: string | null
  version: number | null
  ports: { port: number; protocol: string; purpose: string }[]
  install_minutes: number | null
  after_install: string | null
  /** An estimate from the app's install time: we never read the machine's own state. */
  installing: boolean
  ready_at: string | null
}

export interface Machine {
  id: string
  /** The hostname. */
  name: string
  /** Free text shown instead of the hostname. */
  display_name: string | null
  affinity_groups: { id: string; name: string; type_label: string }[]
  /** Its security groups (none: the cloud's default group), and whether its network takes them. */
  security_groups: { id: string; name: string }[]
  security_groups_enabled: boolean
  /** The marketplace app it was made from: in full on its own page, only the id in lists. */
  app: MachineApp | { id: string } | null
  /** Its add-ons, on its own page only. */
  addons: MachineAddon[] | null
  /** The boot disk's size: chosen with the machine and billed as a volume (separate), or included in an older size. */
  boot_disk_gb: number
  boot_disk_separate: boolean
  project: { id: string; name: string }
  status: MachineStatus
  busy: boolean
  pending_operation: string | null
  failure_message: string | null
  region: { id: string; code: string; name: string; location: string | null; country_code: string | null }
  image: { id: string; name: string; os_family: string; icon_url: string | null; access: ImageAccess }
  size: { id: string; code: string; name: string; cpu: number; memory_mb: number; disk_gb: number; custom?: boolean }
  network: { id: string; name: string; cidr: string } | null
  billing_cycle: BillingCycle
  /** Yearly, collected in 12 monthly instalments (a one-year commitment). */
  paid_monthly: boolean
  billing_change_pending: boolean
  /** A billing change scheduled for the end of the term */
  billing_switch: { to: BillingCycle; at: string | null } | null
  /** A resize scheduled for the end of its year paid monthly (stopped, resized, started again). */
  scheduled_resize: { size: { id: string; name: string | null }; at: string | null } | null
  licence_name: string | null
  public_ipv4: boolean
  public_ip: string | null
  /** Its public IP record (firewall rules), once one is being acquired. */
  public_ip_id?: string | null
  /** This month's traffic (UTC): GB in and out, the outbound billed, and the plan's included outbound GB. */
  traffic?: { in_gb: string; out_gb: string; billed_out_gb: string; included_out_gb: number | null } | null
  /** The ISO in its CD drive (ISO library). */
  iso?: { id: string; name: string | null; status: 'attaching' | 'attached' | 'detaching' } | null
  private_ip: string | null
  ssh_key_name: string | null
  price: Price | null
  created_at: string
  running_since: string | null
  destroyed_at: string | null
  events: { action: string; outcome: string; message: string | null; user: string | null; at: string }[] | null
}

/** A machine's metrics (CloudStack listVirtualMachinesMetrics, read every 5 minutes); rates in KB/s. */
export type MetricsRange = '1h' | '24h' | '7d' | '30d'
export interface MachineMetrics {
  range: MetricsRange
  bucket: string
  /** null unless a reading is recent (machine running, sampling working) */
  latest: {
    sampled_at: string; cpu_percent: number; cpu_count: number; memory_used_mb: number; memory_total_mb: number
    boot_disk_used_gb: number | null; boot_disk_gb: number
    disk_read_kbps: number | null; disk_write_kbps: number | null; net_in_kbps: number | null; net_out_kbps: number | null
  } | null
  points: { t: string; cpu_percent: number; cpu_max_percent: number; memory_used_mb: number; disk_read_kbps: number | null; disk_write_kbps: number | null; net_in_kbps: number | null; net_out_kbps: number | null }[]
}

/** 512 KB/s, 3.4 MB/s */
export const rate = (kbps: number | null | undefined) => (kbps == null ? '—' : kbps >= 1024 ? `${(kbps / 1024).toFixed(1)} MB/s` : `${Math.round(kbps)} KB/s`)

export interface Limits { max_machines: number; max_vcpus: number; machines: number; vcpus: number }
/** `project` null: every project's machines can use it. */
export interface SshKey { id: string; name: string; type: string; fingerprint: string; created_at: string; project: { id: string; name: string | null } | null }

const base = (org: string) => `/api/v1/organizations/${org}`

export const computeApi = {
  catalog: async (org: string) => {
    const catalog = (await api.get<{ data: Catalog }>(`${base(org)}/catalog`)).data.data
    rememberCycles(catalog.billing_cycles)
    return catalog
  },
  machines: async (org: string, query: ListQuery = {}) => (await api.get<{ data: Machine[]; meta: ListMeta; limits: Limits }>(`${base(org)}/virtual-machines`, { params: query })).data,
  metrics: async (org: string, id: string, range: MetricsRange) => (await api.get<{ data: MachineMetrics }>(`${base(org)}/virtual-machines/${id}/metrics`, { params: { range } })).data.data,
  machine: async (org: string, id: string) => (await api.get<{ data: Machine }>(`${base(org)}/virtual-machines/${id}`)).data.data,
  create: async (org: string, body: unknown) => (await api.post<{ data: Machine & { initial_password: string | null; coupon: CouponOutcome } }>(`${base(org)}/virtual-machines`, body)).data.data,
  addAddon: async (org: string, id: string, code: string) => (await api.post<{ data: MachineAddon }>(`${base(org)}/virtual-machines/${id}/addons`, { code })).data.data,
  removeAddon: async (org: string, id: string, addon: string) => (await api.delete<{ data: MachineAddon }>(`${base(org)}/virtual-machines/${id}/addons/${addon}`)).data.data,
  resize: async (org: string, id: string, sizeId: string, timing: 'now' | 'term_end' = 'now', custom?: { cpu: number; memory_gb: number }) => (await api.post<{ data: Machine }>(`${base(org)}/virtual-machines/${id}/resize`, { size_id: sizeId, timing, ...custom })).data.data,
  resizePreview: async (org: string, id: string, sizeId: string) => (await api.get<{ data: ResizePreview }>(`${base(org)}/virtual-machines/${id}/resize-preview`, { params: { size_id: sizeId } })).data.data,
  cancelScheduledResize: async (org: string, id: string) => (await api.delete<{ data: Machine }>(`${base(org)}/virtual-machines/${id}/scheduled-resize`)).data.data,
  changeBilling: async (org: string, id: string, cycle: BillingCycle, timing: 'now' | 'term_end' = 'now', paidMonthly = false) => (await api.post<{ data: Machine }>(`${base(org)}/virtual-machines/${id}/billing`, { billing_cycle: cycle, paid_monthly: paidMonthly, timing })).data.data,
  cancelBillingSwitch: async (org: string, id: string) => (await api.delete<{ data: Machine }>(`${base(org)}/virtual-machines/${id}/billing-switch`)).data.data,
  /** A short-lived URL of the running machine's console. */
  console: async (org: string, id: string) => (await api.post<{ data: { url: string } }>(`${base(org)}/virtual-machines/${id}/console`)).data.data.url,
  resetPassword: async (org: string, id: string) => (await api.post<{ data: { password: string } }>(`${base(org)}/virtual-machines/${id}/reset-password`)).data.data.password,
  settings: async (org: string, id: string) => (await api.get<{ data: { key: string; value: string | null; options: string[] }[] }>(`${base(org)}/virtual-machines/${id}/settings`)).data.data,
  updateSettings: async (org: string, id: string, settings: Record<string, string | null>) => (await api.put(`${base(org)}/virtual-machines/${id}/settings`, { settings })).data,
  setSecurityGroups: async (org: string, id: string, groupIds: string[]) => (await api.put<{ data: Machine }>(`${base(org)}/virtual-machines/${id}/security-groups`, { security_group_ids: groupIds })).data.data,
  setAffinity: async (org: string, id: string, groupIds: string[]) => (await api.put<{ data: Machine }>(`${base(org)}/virtual-machines/${id}/affinity-groups`, { affinity_group_ids: groupIds })).data.data,
  nics: async (org: string, id: string) => (await api.get<{ data: MachineNic[] }>(`${base(org)}/virtual-machines/${id}/nics`)).data.data,
  addNic: async (org: string, id: string, networkId: string, ip: string | null) => (await api.post<{ data: Machine }>(`${base(org)}/virtual-machines/${id}/nics`, { network_id: networkId, ip_address: ip })).data.data,
  removeNic: async (org: string, id: string, nicId: string) => (await api.delete<{ data: Machine }>(`${base(org)}/virtual-machines/${id}/nics/${nicId}`)).data.data,
  defaultNic: async (org: string, id: string, nicId: string) => (await api.post<{ data: Machine }>(`${base(org)}/virtual-machines/${id}/nics/${nicId}/default`)).data.data,
  reinstall: async (org: string, id: string, imageId: string) => (await api.post<{ data: Machine }>(`${base(org)}/virtual-machines/${id}/reinstall`, { image_id: imageId })).data.data,
  resetSshKey: async (org: string, id: string, sshKeyId: string) => (await api.post<{ data: Machine }>(`${base(org)}/virtual-machines/${id}/ssh-key`, { ssh_key_id: sshKeyId })).data.data,
  rename: async (org: string, id: string, body: { name?: string; display_name: string | null }) => (await api.patch<{ data: Machine }>(`${base(org)}/virtual-machines/${id}`, body)).data.data,
  act: async (org: string, id: string, action: 'start' | 'stop' | 'reboot') => (await api.post<{ data: Machine }>(`${base(org)}/virtual-machines/${id}/${action}`)).data.data,
  destroy: async (org: string, id: string, confirmName: string) => (await api.delete<{ data: Machine }>(`${base(org)}/virtual-machines/${id}`, { data: { confirm_name: confirmName } })).data.data,
  estimate: async (org: string, body: { size_id: string; cpu?: number; memory_gb?: number; image_id?: string; public_ipv4: boolean; billing_cycle: BillingCycle; paid_monthly?: boolean; network_id?: string | null; region_id?: string; boot_disk_gb?: number | null; volumes?: number[]; project_id?: string; coupon?: string; addons?: string[] }) =>
    (await api.post<{ data: Estimate }>(`${base(org)}/virtual-machines/estimate`, body)).data.data,
  sshKeys: async (org: string, projectId?: string) => (await api.get<{ data: SshKey[] }>(`${base(org)}/ssh-keys`, { params: { project_id: projectId || undefined } })).data.data,
  addSshKey: async (org: string, name: string, publicKey: string, projectId: string | null = null) => (await api.post<{ data: SshKey }>(`${base(org)}/ssh-keys`, { name, public_key: publicKey, project_id: projectId })).data.data,
  deleteSshKey: async (org: string, id: string) => { await api.delete(`${base(org)}/ssh-keys/${id}`) },
}

export const memory = (mb: number) => `${Number.isInteger(mb / 1024) ? mb / 1024 : (mb / 1024).toFixed(1)} GB`

/** Every resource's status, in words and colour (one badge style across the portal). */
const statusWords: Record<string, string> = {
  provisioning: 'Creating', creating: 'Creating', running: 'Running', starting: 'Starting', stopping: 'Stopping', stopped: 'Stopped',
  rebooting: 'Rebooting', destroying: 'Destroying', destroyed: 'Destroyed', failed: 'Failed', available: 'Available', attaching: 'Attaching',
  attached: 'Attached', detaching: 'Detaching', deleting: 'Deleting', deleted: 'Deleted', implemented: 'Active', allocated: 'Not in use', resizing: 'Resizing', ready: 'Ready', reverting: 'Reverting', open: 'Due', paid: 'Paid', succeeded: 'Succeeded', pending: 'Processing', requires_action: 'Not completed', canceled: 'Cancelled', refunded: 'Refunded', partially_refunded: 'Partly refunded', void: 'Void', uncollectible: 'Written off',
  active: 'Active', adding: 'Adding', removing: 'Leaving', waiting: 'Waiting', applying: 'Applying',
  scaling: 'Scaling', upgrading: 'Upgrading', alert: 'Needs attention', paused: 'Paused', updating: 'Updating',
}
export const statusText = (status: string) => statusWords[status] ?? status

/** Badge colours (theme tokens only): working, idle, gone, broken; anything in progress is amber. */
export const statusTone = (status: string) => ({
  paid: 'bg-success text-success-foreground', succeeded: 'bg-success text-success-foreground', running: 'bg-success text-success-foreground', attached: 'bg-success text-success-foreground', ready: 'bg-success text-success-foreground', implemented: 'bg-success text-success-foreground', active: 'bg-success text-success-foreground',
  stopped: 'bg-secondary text-secondary-foreground', paused: 'bg-secondary text-secondary-foreground', available: 'bg-secondary text-secondary-foreground', allocated: 'bg-secondary text-secondary-foreground',
  destroyed: 'bg-muted text-muted-foreground', deleted: 'bg-muted text-muted-foreground', void: 'bg-muted text-muted-foreground', canceled: 'bg-muted text-muted-foreground', refunded: 'bg-muted text-muted-foreground', uncollectible: 'bg-muted text-muted-foreground',
  failed: 'bg-destructive/10 text-destructive',
}[status] ?? 'bg-warning text-warning-foreground')

/** A data volume (Storage). */
export interface Volume {
  id: string
  name: string
  /** A machine's boot disk stays attached and goes with the machine. */
  kind: 'data' | 'boot'
  project: { id: string; name: string }
  size_gb: number
  status: 'creating' | 'available' | 'attaching' | 'attached' | 'detaching' | 'deleting' | 'deleted' | 'failed' | 'resizing'
  busy: boolean
  billing_cycle: BillingCycle
  /** Yearly, collected in 12 monthly instalments (a one-year commitment). */
  paid_monthly: boolean
  /** A billing change scheduled for the end of its term. */
  billing_switch: { to: BillingCycle; paid_monthly: boolean; at: string | null } | null
  failure_message: string | null
  region: { id: string; code: string; name: string; country_code: string | null }
  storage_class: { id: string; name: string } | null
  /** Its plan (a fixed size of its class); null: a custom size. */
  plan: { id: string; name: string } | null
  virtual_machine: { id: string; name: string } | null
  device: string | null
  price: Price | null
  created_at: string
}

/** CloudBill's figures for one volume before ordering. */
export interface OptionEstimate extends Omit<Estimate, 'total'> { offered: boolean; unit_price: Price | null; total: Money | null; /** Each ready-made size (volume plan id), as CloudBill prices it. */ plan_prices?: Record<string, Price> }

/** A point-in-time copy of a volume, or of all a machine's disks; billed per GB-hour while kept. */
export interface Snapshot {
  id: string
  kind: 'volume' | 'machine'
  name: string
  size_gb: number
  /** A machine snapshot that kept its memory too: reverting resumes the machine running. */
  with_memory: boolean
  status: 'creating' | 'ready' | 'reverting' | 'deleting' | 'failed'
  of: { id: string; name: string; status: string; region_id: string; storage_class_id: string | null; disk: 'boot' | 'data' | null } | null
  busy: boolean
  failure_message: string | null
  ready_at: string | null
  created_at: string
}
export interface SnapshotQuery { kind: 'volume' | 'machine'; status?: string; page?: number; q?: string; volume_id?: string; virtual_machine_id?: string; project_id?: string }

export const snapshotApi = {
  list: async (org: string, query: SnapshotQuery) =>
    (await api.get<{ data: Snapshot[]; meta: ListMeta & { max: number; offered: boolean; per_gb: Price | null } }>(`${base(org)}/snapshots`, { params: query })).data,
  take: async (org: string, body: { name: string; volume_id?: string; virtual_machine_id?: string; snapshot_memory?: boolean }) => (await api.post<{ data: Snapshot }>(`${base(org)}/snapshots`, body)).data.data,
  revert: async (org: string, id: string) => (await api.post<{ data: Snapshot }>(`${base(org)}/snapshots/${id}/revert`)).data.data,
  /** A new volume from a volume snapshot. */
  toTemplate: async (org: string, id: string, body: Record<string, unknown>) => (await api.post<{ data: { id: string; name: string } }>(`${base(org)}/snapshots/${id}/template`, body)).data.data,
  toVolume: async (org: string, id: string, body: { name: string }) => (await api.post<{ data: Volume }>(`${base(org)}/snapshots/${id}/volume`, body)).data.data,
  remove: async (org: string, id: string) => (await api.delete<{ data: Snapshot }>(`${base(org)}/snapshots/${id}`)).data.data,
}

/** A volume's recurring snapshots (CloudStack snapshot policy). */
export interface SnapshotSchedule { id: string; volume_id: string; interval: 'hourly' | 'daily' | 'weekly' | 'monthly'; minute: number; hour: number | null; day: number | null; timezone: string; keep: number; snapshots: number; created_at: string }

export const storageApi = {
  /** A template of the organization's own from a stopped machine's boot disk. */
  toTemplate: async (org: string, id: string, body: Record<string, unknown>) => (await api.post<{ data: { id: string; name: string } }>(`${base(org)}/volumes/${id}/template`, body)).data.data,
  snapshotSchedules: async (org: string, volumeId: string) => (await api.get<{ data: SnapshotSchedule[] }>(`${base(org)}/volumes/${volumeId}/snapshot-schedules`)).data.data,
  addSnapshotSchedule: async (org: string, volumeId: string, body: { interval: string; minute: number; hour: number | null; day: number | null; timezone: string; keep: number }) =>
    (await api.post<{ data: SnapshotSchedule }>(`${base(org)}/volumes/${volumeId}/snapshot-schedules`, body)).data.data,
  removeSnapshotSchedule: async (org: string, id: string) => { await api.delete(`${base(org)}/snapshot-schedules/${id}`) },
  /** All volumes, or those of one machine (including ones on their way to it). */
  volumes: async (org: string, query: ListQuery & { virtual_machine_id?: string } = {}) =>
    (await api.get<{ data: Volume[]; meta: ListMeta; limits: { max_volume_gb: number; volume_gb: number; min_gb: number; max_gb: number } }>(`${base(org)}/volumes`, { params: query })).data,
  create: async (org: string, body: unknown) => (await api.post<{ data: Volume & { coupon: CouponOutcome } }>(`${base(org)}/volumes`, body)).data.data,
  attach: async (org: string, id: string, machine: string) => (await api.post<{ data: Volume }>(`${base(org)}/volumes/${id}/attach`, { virtual_machine_id: machine })).data.data,
  detach: async (org: string, id: string) => (await api.post<{ data: Volume }>(`${base(org)}/volumes/${id}/detach`)).data.data,
  /** A larger custom size, or a (larger) plan of its storage class. */
  grow: async (org: string, id: string, to: { size_gb: number } | { volume_plan_id: string }) => (await api.post<{ data: Volume }>(`${base(org)}/volumes/${id}/resize`, to)).data.data,
  destroy: async (org: string, id: string) => (await api.delete<{ data: Volume }>(`${base(org)}/volumes/${id}`)).data.data,
  changeBilling: async (org: string, id: string, cycle: BillingCycle, timing: 'now' | 'term_end', paidMonthly = false) =>
    (await api.post<{ data: Volume }>(`${base(org)}/volumes/${id}/billing`, { billing_cycle: cycle, timing, paid_monthly: paidMonthly })).data.data,
  cancelBillingSwitch: async (org: string, id: string) => (await api.delete<{ data: Volume }>(`${base(org)}/volumes/${id}/billing-switch`)).data.data,
  estimate: async (org: string, sizeGb: number, cycle: BillingCycle, paidMonthly = false, coupon?: string, place?: { region_id: string; storage_class_id: string }) =>
    (await api.post<{ data: OptionEstimate }>(`${base(org)}/volumes/estimate`, { size_gb: sizeGb, billing_cycle: cycle, paid_monthly: paidMonthly, coupon: coupon || undefined, ...place })).data.data,
}

/** An isolated guest network (Network). */
/** A machine schedule: an action at the times a cron expression gives, in a time zone. */
export interface MachineSchedule { id: string; action: string; action_label: string; cron: string; timezone: string; starts_at: string | null; ends_at: string | null; enabled: boolean; description: string | null; next_run_at: string | null; held: boolean }
type ScheduleBody = { action: string; cron: string; timezone: string; starts_at: string | null; ends_at: string | null; enabled: boolean; description: string | null }
export const scheduleApi = {
  list: async (org: string, machine: string) => (await api.get<{ data: MachineSchedule[]; meta: { actions: Record<string, string> } }>(`${base(org)}/virtual-machines/${machine}/schedules`)).data,
  create: async (org: string, machine: string, body: ScheduleBody) => (await api.post<{ data: MachineSchedule }>(`${base(org)}/virtual-machines/${machine}/schedules`, body)).data.data,
  update: async (org: string, machine: string, id: string, body: ScheduleBody) => (await api.put<{ data: MachineSchedule }>(`${base(org)}/virtual-machines/${machine}/schedules/${id}`, body)).data.data,
  remove: async (org: string, machine: string, id: string) => { await api.delete(`${base(org)}/virtual-machines/${machine}/schedules/${id}`) },
}

/** A security group: a project's firewall in a region for machines on security-group networks. */
export interface SecurityGroupRule { id: string; direction: 'ingress' | 'egress'; protocol: 'tcp' | 'udp' | 'icmp' | 'all'; start_port: number | null; end_port: number | null; cidr: string; status: 'adding' | 'active' | 'deleting' | 'deleted' | 'failed'; busy: boolean; failure_message: string | null }
export interface SecurityGroup { id: string; name: string; description: string | null; region_id: string; project_id: string; machines: number; rules: SecurityGroupRule[]; created_at: string }
export const securityGroupApi = {
  list: async (org: string, query: { region_id?: string; project_id?: string } = {}) => (await api.get<{ data: SecurityGroup[] }>(`${base(org)}/security-groups`, { params: query })).data.data,
  show: async (org: string, id: string) => (await api.get<{ data: SecurityGroup }>(`${base(org)}/security-groups/${id}`)).data.data,
  create: async (org: string, body: { region_id: string; name: string; description: string | null }) => (await api.post<{ data: SecurityGroup }>(`${base(org)}/security-groups`, body)).data.data,
  remove: async (org: string, id: string) => { await api.delete(`${base(org)}/security-groups/${id}`) },
  addRule: async (org: string, id: string, body: { direction: string; protocol: string; start_port: number | null; end_port: number | null; cidr: string }) =>
    (await api.post<{ data: SecurityGroupRule }>(`${base(org)}/security-groups/${id}/rules`, body)).data.data,
  removeRule: async (org: string, id: string) => (await api.delete<{ data: SecurityGroupRule }>(`${base(org)}/security-group-rules/${id}`)).data.data,
}

/** An affinity group: a project's machines in a region kept apart, or together, on hosts. */
export interface AffinityGroup { id: string; name: string; type: string; type_label: string; description: string | null; status: 'creating' | 'ready' | 'deleting' | 'deleted' | 'failed'; busy: boolean; failure_message: string | null; region_id: string; project_id: string; machines: number; created_at: string }
export const affinityApi = {
  list: async (org: string, regionId?: string) => (await api.get<{ data: AffinityGroup[]; meta: { types: Record<string, string> } }>(`${base(org)}/affinity-groups`, { params: { region_id: regionId } })).data,
  create: async (org: string, body: { region_id: string; name: string; type: string; description: string | null }) => (await api.post<{ data: AffinityGroup }>(`${base(org)}/affinity-groups`, body)).data.data,
  remove: async (org: string, id: string) => (await api.delete<{ data: AffinityGroup }>(`${base(org)}/affinity-groups/${id}`)).data.data,
}

/** One of a machine's network interfaces (NICs). */
export interface MachineNic { id: string; ip_address: string | null; mac_address: string | null; is_default: boolean; network: { id: string; name: string; kind: string; cidr: string | null } | null }

/** An isolated network's egress rule: an exception to its type's default (allow all, or deny all). */
export interface EgressRule { id: string; protocol: 'tcp' | 'udp' | 'icmp' | 'all'; start_port: number | null; end_port: number | null; cidrs: string[]; dest_cidrs: string[]; status: 'adding' | 'active' | 'deleting' | 'deleted' | 'failed'; busy: boolean; failure_message: string | null }

/** A custom compute plan's limits and memory prices (docs/CUSTOM_COMPUTE.md). */
export interface CustomPlan {
  min_cpu: number
  max_cpu: number
  min_memory_gb: number
  max_memory_gb: number
  min_memory_per_cpu_gb: number
  max_memory_per_cpu_gb: number
  memory_prices: CyclePrices
}

export interface Network {
  /** isolated, l2 (no range), vpc_tier or shared (the provider's). */
  kind: 'isolated' | 'l2' | 'vpc_tier' | 'shared'
  id: string
  name: string
  description: string | null
  project: { id: string; name: string }
  status: 'allocated' | 'implemented' | 'deleting' | 'deleted'
  busy: boolean
  failure_message: string | null
  region: { id: string; code: string; name: string; country_code: string | null }
  offering: { id: string; name: string; services: string[]; egress_default_allow: boolean }
  cidr: string | null
  gateway: string | null
  dns: string | null
  source_nat_ip: string | null
  /** A VPC tier: its VPC (billed with it). */
  vpc?: { id: string; name: string } | null
  billing_cycle: BillingCycle
  /** Yearly, collected in 12 monthly instalments (a one-year commitment). */
  paid_monthly: boolean
  /** A billing change scheduled for the end of its term. */
  billing_switch: { to: BillingCycle; paid_monthly: boolean; at: string | null } | null
  price: Price | null
  /** Not billed: a free network type (or the provider's shared network). */
  free?: boolean
  machine_count: number | null
  created_at: string
  implemented_at: string | null
  machines?: { id: string; name: string; status: string; busy: boolean; private_ip: string | null; public_ip: string | null; image: string; size: string }[]
}

/** An inbound firewall rule on a public IP (docs/NETWORKING.md, N2). */
export interface FirewallRule {
  id: string
  protocol: 'tcp' | 'udp' | 'icmp'
  start_port: number | null
  end_port: number | null
  cidrs: string[]
  status: 'adding' | 'active' | 'deleting' | 'deleted' | 'failed'
  busy: boolean
  failure_message: string | null
}

export interface PortForwardingRule {
  id: string
  protocol: 'tcp' | 'udp'
  public_start: number
  public_end: number
  private_start: number
  private_end: number
  virtual_machine: { id: string; name: string | null; private_ip: string | null }
  status: FirewallRule['status']
  busy: boolean
  failure_message: string | null
}

export interface LoadBalancer {
  id: string
  name: string
  algorithm: 'roundrobin' | 'leastconn' | 'source'
  protocol: 'tcp' | 'udp'
  public_port: number
  private_port: number
  status: FirewallRule['status']
  busy: boolean
  failure_message: string | null
  /** Sticky sessions: null when off. */
  stickiness: { method: StickinessMethod | null; params: Record<string, string>; status: 'applying' | 'active' | 'removing' | null; busy: boolean } | null
  stickiness_failure: string | null
  machines: { id: string; name: string; private_ip: string | null; status: 'waiting' | 'adding' | 'active' | 'removing' | 'removed' | 'failed'; failure_message: string | null }[]
}
export type StickinessMethod = 'LbCookie' | 'AppCookie' | 'SourceBased'

export interface PublicIp {
  id: string
  address: string | null
  status: 'acquiring' | 'ready' | 'releasing' | 'released' | 'failed'
  busy: boolean
  failure_message: string | null
  /** The machine it points at (a machine's own IP, static NAT). */
  virtual_machine_id: string | null
  /** Acquired by hand: billed per IP, used for port forwarding. */
  extra: boolean
  /** source: a network's outbound address (read-only, id "source-nat:{network}"); static: all ports to virtual_machine (firewall only); null: port forwarding and load balancing */
  nat: 'source' | 'static' | null
  source_nat: boolean
  network_id: string | null
  /** On its own page: whether load balancers are offered, billed, and what one costs. */
  load_balancers_offered?: boolean
  load_balancers_billed?: boolean
  load_balancer_price?: Price | null
  /** Its network (for a VPC's source NAT address: the VPC). */
  network: { id: string; name: string; region: { name: string; country_code: string | null } }
  /** The VPC whose tier it serves: inbound traffic is the tier's network ACL's, no firewall. */
  vpc: { id: string; name: string } | null
  virtual_machine: { id: string; name: string | null } | null
  created_at: string
  firewall_rules: FirewallRule[]
  port_forwarding_rules: PortForwardingRule[]
  load_balancers: LoadBalancer[]
}

export interface NetworkAclRule {
  id: string
  number: number
  protocol: 'tcp' | 'udp' | 'icmp' | 'all'
  start_port: number | null
  end_port: number | null
  cidrs: string[]
  action: 'allow' | 'deny'
  direction: 'ingress' | 'egress'
  icmp_type: number | null
  icmp_code: number | null
  reason: string | null
  status: 'waiting' | 'adding' | 'active' | 'deleting' | 'deleted' | 'failed'
  failure_message: string | null
}

/** A VPC tier's network ACL: allow_all (the VPC default) until its first rule. */
export interface NetworkAcl {
  /** allow_all / deny_all: a built-in default; rules: the list's */
  mode: 'allow_all' | 'deny_all' | 'rules'
  vpc_id: string
  list: { id: string; name: string; status: NetworkAclList['status'] } | null
  busy: boolean
  rules: NetworkAclRule[]
}

/** A VPC's ACL list; the built-in default_allow / default_deny have those ids and no rules. */
export interface NetworkAclList {
  id: string
  name: string
  description: string | null
  built_in: boolean
  status: 'creating' | 'ready' | 'deleting' | 'deleted' | 'failed'
  busy: boolean
  failure_message: string | null
  rules: NetworkAclRule[]
  tiers: { id: string; name: string }[]
}

export const aclApi = {
  show: async (org: string, network: string) => (await api.get<{ data: NetworkAcl }>(`${base(org)}/networks/${network}/acl`)).data.data,
  add: async (org: string, network: string, body: Record<string, unknown>) => (await api.post<{ data: NetworkAclRule }>(`${base(org)}/networks/${network}/acl/rules`, body)).data.data,
  remove: async (org: string, id: string) => (await api.delete<{ data: NetworkAclRule }>(`${base(org)}/network-acl-rules/${id}`)).data.data,
  /** list: a list id, default_allow or default_deny */
  replace: async (org: string, network: string, list: string) => (await api.put<{ data: NetworkAcl }>(`${base(org)}/networks/${network}/acl`, { acl_list_id: list })).data.data,
  all: async (org: string) => (await api.get<{ data: (NetworkAclList & { vpc: { id: string; name: string } })[] }>(`${base(org)}/acl-lists`)).data.data,
  lists: async (org: string, vpc: string) => (await api.get<{ data: NetworkAclList[] }>(`${base(org)}/vpcs/${vpc}/acl-lists`)).data.data,
  createList: async (org: string, vpc: string, body: { name: string; description?: string | null }) => (await api.post<{ data: NetworkAclList }>(`${base(org)}/vpcs/${vpc}/acl-lists`, body)).data.data,
  updateList: async (org: string, id: string, body: { name: string; description: string | null }) => (await api.patch<{ data: NetworkAclList }>(`${base(org)}/acl-lists/${id}`, body)).data.data,
  updateRule: async (org: string, id: string, body: Record<string, unknown>) => (await api.patch<{ data: NetworkAclRule }>(`${base(org)}/network-acl-rules/${id}`, body)).data.data,
  deleteList: async (org: string, id: string) => (await api.delete<{ data: NetworkAclList }>(`${base(org)}/acl-lists/${id}`)).data.data,
  addToList: async (org: string, id: string, body: Record<string, unknown>) => (await api.post<{ data: NetworkAclRule }>(`${base(org)}/acl-lists/${id}/rules`, body)).data.data,
}

export interface MachineBackups {
  status: 'off' | 'enabling' | 'on' | 'backing_up' | 'disabling'
  busy: boolean
  failure_message: string | null
  plan_id: string | null
  plans: { id: string; name: string; description: string | null; per_gb: Price | null }[]
  /** The machine's disks: about the size of each backup. */
  disk_gb: number
  backups: { id: string; size_gb: number; status: 'ready' | 'restoring' | 'deleting'; taken_at: string; failure_message: string | null }[]
}

/** A backup in the organization's list, with its machine. */
export interface BackupRow { id: string; size_gb: number; status: 'ready' | 'restoring' | 'deleting' | 'deleted'; taken_at: string; failure_message: string | null
  machine: { id: string; name: string; status: string; region_id: string; project_id: string } }

/** An organization's own template or ISO (docs/IMAGES.md). */
export interface PrivateImage {
  id: string; kind: 'template' | 'iso'; name: string; description: string | null; status: 'registering' | 'ready' | 'failed'; busy: boolean; failure_message: string | null
  region_id: string; project_id: string; os_type_id: string | null; os_name: string | null; os_family: string; operating_system_id: string | null; icon_url: string | null; format: string | null; source: 'url' | 'upload' | null; size_gb: number | null
  password_enabled: boolean; ssh_key_method: 'provider' | 'user_data' | 'none'; default_username: string; billed: boolean; created_at: string
}
export interface ImageUploadTarget { url: string; metadata: string; signature: string; expires: string }
export const imagesApi = {
  list: async (org: string, query: { kind?: 'template' | 'iso'; region_id?: string } = {}) =>
    (await api.get<{ data: PrivateImage[]; meta: { formats: string[]; max: number; billed: boolean; per_gb: Price | null } }>(`${base(org)}/images`, { params: query })).data,
  /** The cloud's OS types, and the portal's operating systems (their icons). */
  osTypes: async (org: string, regionId: string) => (await api.get<{ data: { id: string; name: string }[]; operating_systems: { id: string; name: string; family: string }[] }>(`${base(org)}/os-types`, { params: { region_id: regionId } })).data,
  register: async (org: string, body: Record<string, unknown>) => (await api.post<{ data: PrivateImage & { upload: ImageUploadTarget | null } }>(`${base(org)}/images`, body)).data.data,
  update: async (org: string, id: string, body: { name: string; description: string | null; os_type_id: string; operating_system_id: string | null }) => (await api.patch<{ data: PrivateImage }>(`${base(org)}/images/${id}`, body)).data.data,
  remove: async (org: string, id: string) => { await api.delete(`${base(org)}/images/${id}`) },
}

/** Sends a file straight to the cloud's storage (CloudStack's upload: a POST with its signature headers), reporting progress. */
export function uploadImageFile(target: ImageUploadTarget, file: File, onProgress: (percent: number) => void): Promise<void> {
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest()
    xhr.open('POST', target.url)
    xhr.setRequestHeader('X-signature', target.signature)
    xhr.setRequestHeader('X-metadata', target.metadata)
    xhr.setRequestHeader('X-expires', target.expires)
    xhr.upload.onprogress = (e) => { if (e.lengthComputable) onProgress(Math.round((e.loaded / e.total) * 100)) }
    xhr.onload = () => (xhr.status >= 200 && xhr.status < 300 ? resolve() : reject(new Error(`The cloud refused the file (${xhr.status}).`)))
    xhr.onerror = () => reject(new Error('The upload could not reach the cloud\'s storage. It may only be reachable from the provider\'s network.'))
    const form = new FormData()
    form.append('file', file)
    xhr.send(form)
  })
}

export const backupApi = {
  show: async (org: string, machine: string) => (await api.get<{ data: MachineBackups }>(`${base(org)}/virtual-machines/${machine}/backups`)).data.data,
  enable: async (org: string, machine: string, plan: string) => (await api.post(`${base(org)}/virtual-machines/${machine}/backup-plan`, { backup_plan_id: plan })).data,
  disable: async (org: string, machine: string) => (await api.delete(`${base(org)}/virtual-machines/${machine}/backup-plan`)).data,
  now: async (org: string, machine: string) => (await api.post(`${base(org)}/virtual-machines/${machine}/backups`)).data,
  restore: async (org: string, id: string) => (await api.post(`${base(org)}/backups/${id}/restore`)).data,
  /** Every backup of the organization's machines, newest first. */
  all: async (org: string) => (await api.get<{ data: BackupRow[] }>(`${base(org)}/backups`)).data.data,
  disks: async (org: string, id: string) => (await api.get<{ data: { id: string; type: string; size_gb: number }[] }>(`${base(org)}/backups/${id}/disks`)).data.data,
  restoreVolume: async (org: string, id: string, body: { volume_id: string; virtual_machine_id: string }) => (await api.post(`${base(org)}/backups/${id}/restore-volume`, body)).data,
  remove: async (org: string, id: string) => (await api.delete(`${base(org)}/backups/${id}`)).data,
}

export const isoApi = {
  list: async (org: string, machine: string) =>
    (await api.get<{ data: { offered: { id: string; name: string; os: string | null; bootable: boolean }[]; attached: { id: string; name: string | null; status: string; failure_message: string | null } | null } }>(`${base(org)}/virtual-machines/${machine}/isos`)).data.data,
  attach: async (org: string, machine: string, isoId: string) => (await api.post(`${base(org)}/virtual-machines/${machine}/iso`, { iso_id: isoId })).data,
  detach: async (org: string, machine: string) => (await api.delete(`${base(org)}/virtual-machines/${machine}/iso`)).data,
}

export const publicIpApi = {
  show: async (org: string, id: string) => (await api.get<{ data: PublicIp }>(`${base(org)}/public-ips/${id}`)).data.data,
  addRule: async (org: string, id: string, body: { protocol: string; start_port?: number | null; end_port?: number | null; cidrs?: string[] }) =>
    (await api.post<{ data: FirewallRule }>(`${base(org)}/public-ips/${id}/firewall-rules`, body)).data.data,
  deleteRule: async (org: string, id: string) => (await api.delete<{ data: FirewallRule }>(`${base(org)}/firewall-rules/${id}`)).data.data,
  enableStaticNat: async (org: string, id: string, machine: string) => (await api.post<{ data: PublicIp }>(`${base(org)}/public-ips/${id}/static-nat`, { virtual_machine_id: machine })).data.data,
  disableStaticNat: async (org: string, id: string) => (await api.delete<{ data: PublicIp }>(`${base(org)}/public-ips/${id}/static-nat`)).data.data,
  all: async (org: string, query: { project_id?: string } = {}) => (await api.get<{ data: PublicIp[] }>(`${base(org)}/public-ips`, { params: query })).data.data,
  ofNetwork: async (org: string, network: string) => (await api.get<{ data: PublicIp[] }>(`${base(org)}/networks/${network}/public-ips`)).data.data,
  acquire: async (org: string, network: string) => (await api.post<{ data: PublicIp }>(`${base(org)}/networks/${network}/public-ips`)).data.data,
  release: async (org: string, id: string) => (await api.delete<{ data: PublicIp }>(`${base(org)}/public-ips/${id}`)).data.data,
  addForward: async (org: string, id: string, body: { protocol: string; public_start: number; public_end?: number | null; private_start: number; private_end?: number | null; virtual_machine_id: string }) =>
    (await api.post<{ data: PortForwardingRule }>(`${base(org)}/public-ips/${id}/port-forwarding-rules`, body)).data.data,
  updateForward: async (org: string, id: string, body: { virtual_machine_id: string; private_start: number }) => (await api.patch(`${base(org)}/port-forwarding-rules/${id}`, body)).data,
  updateBalancer: async (org: string, id: string, body: { name: string; algorithm: string }) => (await api.patch<{ data: LoadBalancer }>(`${base(org)}/load-balancers/${id}`, body)).data.data,
  addBalancer: async (org: string, id: string, body: { name: string; algorithm: string; protocol: string; public_port: number; private_port?: number | null; virtual_machine_ids: string[] }) =>
    (await api.post<{ data: LoadBalancer }>(`${base(org)}/public-ips/${id}/load-balancers`, body)).data.data,
  stickiness: async (org: string, id: string, body: { method: StickinessMethod | 'none'; cookie_name?: string; holdtime?: string; expire?: string; table_size?: string }) =>
    (await api.put<{ data: LoadBalancer }>(`${base(org)}/load-balancers/${id}/stickiness`, body)).data.data,
  deleteBalancer: async (org: string, id: string) => (await api.delete<{ data: LoadBalancer }>(`${base(org)}/load-balancers/${id}`)).data.data,
  addBalanced: async (org: string, id: string, machine: string) => (await api.post<{ data: LoadBalancer }>(`${base(org)}/load-balancers/${id}/machines`, { virtual_machine_id: machine })).data.data,
  removeBalanced: async (org: string, id: string, machine: string) => (await api.delete<{ data: LoadBalancer }>(`${base(org)}/load-balancers/${id}/machines/${machine}`)).data.data,
  deleteForward: async (org: string, id: string) => (await api.delete<{ data: PortForwardingRule }>(`${base(org)}/port-forwarding-rules/${id}`)).data.data,
}

export const networkApi = {
  networks: async (org: string, query: ListQuery & { region_id?: string } = {}) =>
    (await api.get<{ data: Network[]; meta: ListMeta; limits: { max_networks: number; networks: number } }>(`${base(org)}/networks`, { params: query })).data,
  network: async (org: string, id: string) => (await api.get<{ data: Network }>(`${base(org)}/networks/${id}`)).data.data,
  update: async (org: string, id: string, body: { name: string; description: string | null }) => (await api.patch<{ data: Network }>(`${base(org)}/networks/${id}`, body)).data.data,
  restart: async (org: string, id: string, cleanup: boolean) => (await api.post<{ data: Network }>(`${base(org)}/networks/${id}/restart`, { cleanup })).data.data,
  egressRules: async (org: string, id: string) => (await api.get<{ data: EgressRule[]; meta: { default_allow: boolean } }>(`${base(org)}/networks/${id}/egress-rules`)).data,
  addEgressRule: async (org: string, id: string, body: { protocol: string; start_port: number | null; end_port: number | null; cidrs: string[]; dest_cidrs: string[] }) =>
    (await api.post<{ data: EgressRule }>(`${base(org)}/networks/${id}/egress-rules`, body)).data.data,
  deleteEgressRule: async (org: string, id: string) => (await api.delete<{ data: EgressRule }>(`${base(org)}/egress-rules/${id}`)).data.data,
  create: async (org: string, body: unknown) => (await api.post<{ data: Network & { coupon: CouponOutcome } }>(`${base(org)}/networks`, body)).data.data,
  destroy: async (org: string, id: string) => (await api.delete<{ data: Network }>(`${base(org)}/networks/${id}`)).data.data,
  changeBilling: async (org: string, id: string, cycle: BillingCycle, timing: 'now' | 'term_end', paidMonthly = false) =>
    (await api.post<{ data: Network }>(`${base(org)}/networks/${id}/billing`, { billing_cycle: cycle, timing, paid_monthly: paidMonthly })).data.data,
  cancelBillingSwitch: async (org: string, id: string) => (await api.delete<{ data: Network }>(`${base(org)}/networks/${id}/billing-switch`)).data.data,
  estimate: async (org: string, offeringId: string, regionId: string, cycle: BillingCycle, projectId?: string, paidMonthly = false, coupon?: string) =>
    (await api.post<{ data: OptionEstimate & { suggested_cidr: string } }>(`${base(org)}/networks/estimate`, { offering_id: offeringId, region_id: regionId, billing_cycle: cycle, project_id: projectId || undefined, paid_monthly: paidMonthly, coupon: coupon || undefined })).data.data,
}

/** A tier: a network inside a VPC, for machines (docs/NETWORKING.md, VPCs). */
export interface VpcTier { id: string; name: string; cidr: string; gateway: string; status: Network['status']; machine_count: number; billed: boolean }
/** A virtual private cloud: one range in one region, with tiers. Billed from when it is ready. */
export interface Vpc {
  id: string; name: string; description: string | null; cidr: string; status: 'creating' | 'ready' | 'deleting' | 'deleted' | 'failed'; busy: boolean; failure_message: string | null
  project: { id: string; name: string }; region: { id: string; code: string; name: string; country_code: string | null }; type: { id: string; name: string }
  source_nat_ip: string | null; billing_cycle: BillingCycle; paid_monthly: boolean; tiers: VpcTier[]; created_at: string; ready_at: string | null
  /** On its own page: what a new tier costs (null with tiers_billed false: free). */
  tier_price?: Price | null; tiers_billed?: boolean
}
export const vpcApi = {
  vpcs: async (org: string, query: ListQuery = {}) => (await api.get<{ data: Vpc[]; meta: ListMeta; limits: { max_vpcs: number } }>(`${base(org)}/vpcs`, { params: query })).data,
  vpc: async (org: string, id: string) => (await api.get<{ data: Vpc }>(`${base(org)}/vpcs/${id}`)).data.data,
  update: async (org: string, id: string, body: { name: string; description: string | null }) => (await api.patch<{ data: Vpc }>(`${base(org)}/vpcs/${id}`, body)).data.data,
  restart: async (org: string, id: string, cleanup: boolean) => (await api.post<{ data: Vpc }>(`${base(org)}/vpcs/${id}/restart`, { cleanup })).data.data,
  create: async (org: string, body: unknown) => (await api.post<{ data: Vpc }>(`${base(org)}/vpcs`, body)).data.data,
  destroy: async (org: string, id: string) => (await api.delete<{ data: Vpc }>(`${base(org)}/vpcs/${id}`)).data.data,
  addTier: async (org: string, id: string, body: { name: string; cidr?: string | null; gateway?: string | null; netmask?: string | null; acl_list_id?: string | null }) => (await api.post<{ data: VpcTier }>(`${base(org)}/vpcs/${id}/tiers`, body)).data.data,
}

/** Friendly names for CloudStack's network services. */
export const serviceLabel: Record<string, string> = {
  Dhcp: 'DHCP', Dns: 'DNS', SourceNat: 'Outbound NAT', StaticNat: 'Static NAT', PortForwarding: 'Port forwarding', Firewall: 'Firewall', Lb: 'Load balancer', Vpn: 'VPN',
}

/** A summary line of what something costs (the purchase dialogs' rows). */
export interface ChargeRow { label: string; value: string; strong?: boolean }

/** "₹0.002 / GB / hour" — a usage rate as it is billed. */
export function rateText(price: Price, per?: string): string {
  return `${formatMoney(price.amount.amount, price.amount.currency)}${per ? ` / ${per}` : ''} / ${unitShort(price.unit)}`
}

/** About a month of a usage rate for a quantity (per-GB prices × GB): an estimate, CloudBill bills the actual hours. */
export function monthlyEstimate(price: Price, quantity = 1): string | null {
  if (!price.monthly) return null
  return formatMoney(multiplyAmount(price.monthly.amount, quantity), price.monthly.currency)
}

/** When usage is charged, by how the organization pays. */
export function usageChargedText(model: 'prepaid' | 'postpaid' | undefined): string {
  if (!model) return 'For the hours used, with your other usage'
  return model === 'prepaid' ? 'From your wallet as it is used' : 'On your monthly invoice, for what you used'
}

/** What a public IP is, CloudStack's way: Source NAT, Static NAT (to a machine), or an extra IP for rules. */
/** An IP with a page of its own: all but a VPC's source NAT address (or one the cloud hasn't named yet), shown with their VPC or network. */
export const hasPage = (ip: PublicIp) => !ip.id.startsWith('source-nat:')

export function ipKind(ip: PublicIp): { label: string; hint: string } {
  if (ip.nat === 'source') return { label: 'Source NAT', hint: 'the network\'s outbound address' }
  if (ip.nat === 'static') return { label: 'Static NAT', hint: `all ports to ${ip.virtual_machine?.name ?? 'its machine'}${ip.extra ? ' · billed per hour' : ' · with the machine'}` }
  return { label: 'Extra IP', hint: 'port forwarding and load balancing · billed per hour' }
}

/** Site-to-site VPN (a VPC's gateway and connections; the organization's customer gateways per region). */
export interface VpnGateway { id: string; status: 'creating' | 'ready' | 'deleting' | 'deleted' | 'failed'; busy: boolean; public_ip: string | null; failure_message: string | null; created_at: string }
export interface VpnCustomerGateway {
  id: string; region_id: string; name: string; gateway: string; cidrs: string[]; ike_policy: string; esp_policy: string; ike_lifetime: number; esp_lifetime: number
  dead_peer_detection: boolean; ike_version: 'ike' | 'ikev1' | 'ikev2'; force_encapsulation: boolean; split_connections: boolean
  status: 'creating' | 'ready' | 'updating' | 'deleting' | 'deleted' | 'failed'; busy: boolean; failure_message: string | null
}
export interface VpnConnection {
  id: string; vpc: { id: string; name: string }; status: 'creating' | 'pending' | 'connected' | 'disconnected' | 'error' | 'resetting' | 'deleting' | 'deleted' | 'failed'; busy: boolean; passive: boolean
  failure_message: string | null; customer_gateway: { id: string; name: string; gateway: string; cidrs: string[] }; billed: boolean; created_at: string
}
export interface VpcVpn { offered: boolean; gateway: VpnGateway | null; connections: VpnConnection[]; customer_gateways: VpnCustomerGateway[]; connection_price: Price | null; connections_billed: boolean }

export const vpnApi = {
  show: async (org: string, vpc: string) => (await api.get<{ data: VpcVpn }>(`${base(org)}/vpcs/${vpc}/vpn`)).data.data,
  enableGateway: async (org: string, vpc: string) => (await api.post<{ data: VpnGateway }>(`${base(org)}/vpcs/${vpc}/vpn-gateway`)).data.data,
  deleteGateway: async (org: string, id: string) => (await api.delete<{ data: VpnGateway }>(`${base(org)}/vpn-gateways/${id}`)).data.data,
  addCustomerGateway: async (org: string, body: Record<string, unknown>) => (await api.post<{ data: VpnCustomerGateway }>(`${base(org)}/vpn-customer-gateways`, body)).data.data,
  customerGateways: async (org: string, region?: string) => (await api.get<{ data: VpnCustomerGateway[] }>(`${base(org)}/vpn-customer-gateways`, { params: { region_id: region } })).data.data,
  updateCustomerGateway: async (org: string, id: string, body: Record<string, unknown>) => (await api.put<{ data: VpnCustomerGateway }>(`${base(org)}/vpn-customer-gateways/${id}`, body)).data.data,
  overview: async (org: string) => (await api.get<{ data: { vpc: { id: string; name: string; region: { name: string; country_code: string | null } }; gateway: VpnGateway | null; connections: VpnConnection[] }[]; meta: { offered: boolean; vpcs: { id: string; name: string }[] } }>(`${base(org)}/site-to-site-vpn`)).data,
  deleteCustomerGateway: async (org: string, id: string) => (await api.delete<{ data: VpnCustomerGateway }>(`${base(org)}/vpn-customer-gateways/${id}`)).data.data,
  connect: async (org: string, vpc: string, body: { customer_gateway_id: string; passive: boolean }) => (await api.post<{ data: VpnConnection }>(`${base(org)}/vpcs/${vpc}/vpn-connections`, body)).data.data,
  reset: async (org: string, id: string) => (await api.post<{ data: VpnConnection }>(`${base(org)}/vpn-connections/${id}/reset`)).data.data,
  disconnect: async (org: string, id: string) => (await api.delete<{ data: VpnConnection }>(`${base(org)}/vpn-connections/${id}`)).data.data,
}

/** A VPC's private gateway on another network of the organization, with static routes through it. */
export interface StaticRoute { id: string; cidr: string; status: 'adding' | 'active' | 'deleting' | 'deleted' | 'failed'; busy: boolean; failure_message: string | null }
export interface PrivateGateway {
  id: string; network: { id: string; name: string; kind: string }; ip_address: string; gateway: string; netmask: string; source_nat: boolean
  acl_list: { id: string; name: string | null } | null; status: 'creating' | 'ready' | 'deleting' | 'deleted' | 'failed'; busy: boolean; failure_message: string | null; routes: StaticRoute[]; created_at: string
}
export const privateGatewayApi = {
  list: async (org: string, vpc: string) => (await api.get<{ data: PrivateGateway[] }>(`${base(org)}/vpcs/${vpc}/private-gateways`)).data.data,
  create: async (org: string, vpc: string, body: Record<string, unknown>) => (await api.post<{ data: PrivateGateway }>(`${base(org)}/vpcs/${vpc}/private-gateways`, body)).data.data,
  remove: async (org: string, id: string) => (await api.delete<{ data: PrivateGateway }>(`${base(org)}/private-gateways/${id}`)).data.data,
  addRoute: async (org: string, id: string, cidr: string) => (await api.post<{ data: StaticRoute }>(`${base(org)}/private-gateways/${id}/static-routes`, { cidr })).data.data,
  removeRoute: async (org: string, id: string) => (await api.delete<{ data: StaticRoute }>(`${base(org)}/static-routes/${id}`)).data.data,
}

/** The first free /24 of a VPC (its tiers' ranges taken), as CloudStack asks for it: gateway (.1) and netmask. */
export function nextTierAddress(vpcCidr: string, taken: string[]): { gateway: string; netmask: string } | null {
  const toInt = (ip: string) => ip.split('.').reduce((n, o) => (n << 8) + Number(o), 0) >>> 0
  const toIp = (n: number) => [24, 16, 8, 0].map((s) => (n >>> s) & 255).join('.')
  const parse = (c: string) => { const [ip, bits] = c.split('/'); const b = Number(bits); const mask = b === 0 ? 0 : (~0 << (32 - b)) >>> 0; return { base: (toInt(ip ?? '0.0.0.0') & mask) >>> 0, bits: b } }
  const outer = parse(vpcCidr)
  if (outer.bits > 24) return null
  const used = taken.filter(Boolean).map(parse)
  for (let n = 0; n < 2 ** (24 - outer.bits); n++) {
    const base = (outer.base + n * 256) >>> 0
    const clash = used.some((u) => { const bits = Math.min(u.bits, 24); const mask = (~0 << (32 - bits)) >>> 0; return ((u.base & mask) >>> 0) === ((base & mask) >>> 0) })
    if (!clash) return { gateway: toIp(base + 1), netmask: '255.255.255.0' }
  }
  return null
}

/** Remote access VPN (L2TP/IPsec) on a network's or VPC's outbound address, for the organization's VPN users. */
export interface RemoteAccessVpn { id: string; status: 'creating' | 'ready' | 'deleting' | 'deleted' | 'failed'; busy: boolean; public_ip: string | null; ip_range: string | null; preshared_key: string | null; failure_message: string | null; billed: boolean }
export interface RemoteAccessVpnState { offered: boolean; available: boolean; unavailable_reason: string | null; vpn: RemoteAccessVpn | null; billed: boolean; price: Price | null }
export interface VpnUser { id: string; region_id: string; username: string; status: 'adding' | 'active' | 'removing' | 'removed' | 'failed'; busy: boolean; failure_message: string | null; created_at: string }
export const remoteVpnApi = {
  state: async (org: string, kind: 'networks' | 'vpcs', id: string) => (await api.get<{ data: RemoteAccessVpnState }>(`${base(org)}/${kind}/${id}/remote-access-vpn`)).data.data,
  enable: async (org: string, kind: 'networks' | 'vpcs', id: string, ipRange: string | null) => (await api.post<{ data: RemoteAccessVpn }>(`${base(org)}/${kind}/${id}/remote-access-vpn`, { ip_range: ipRange })).data.data,
  disable: async (org: string, id: string) => (await api.delete<{ data: RemoteAccessVpn }>(`${base(org)}/remote-access-vpns/${id}`)).data.data,
  all: async (org: string) => (await api.get<{ data: (RemoteAccessVpn & { on: { kind: 'network' | 'vpc'; id: string; name: string; region: string } })[]; meta: { offered: boolean } }>(`${base(org)}/remote-access-vpns`)).data,
  users: async (org: string) => (await api.get<{ data: VpnUser[] }>(`${base(org)}/vpn-users`)).data.data,
  addUser: async (org: string, body: { region_id: string; username: string; password: string }) => (await api.post<{ data: VpnUser }>(`${base(org)}/vpn-users`, body)).data.data,
  removeUser: async (org: string, id: string) => (await api.delete<{ data: VpnUser }>(`${base(org)}/vpn-users/${id}`)).data.data,
}

/** An alert on a machine's metric (docs/MACHINE_ALERTS.md). */
export interface MachineAlert { id: string; metric: 'cpu' | 'memory' | 'disk' | 'network_out'; threshold: string; unit: string; duration_minutes: number; is_enabled: boolean; state: 'ok' | 'firing'; description: string; created_at: string }
export interface MachineAlertIncident { id: string; rule_id: string; alert: string; unit: string; peak: string; started_at: string; resolved_at: string | null; resolution: 'recovered' | 'machine_stopped' | 'rule_changed' | null }
export interface MachineAlertList { data: MachineAlert[]; incidents: MachineAlertIncident[]; meta: { metrics: Record<string, { label: string; unit: string }>; durations: number[]; max: number } }
export interface MachineAlertBody { metric: string; threshold: number; duration_minutes: number; is_enabled: boolean }

export const machineAlertsApi = {
  list: async (org: string, machine: string) => (await api.get<MachineAlertList>(`${base(org)}/virtual-machines/${machine}/alerts`)).data,
  create: async (org: string, machine: string, body: MachineAlertBody) => (await api.post<{ data: MachineAlert }>(`${base(org)}/virtual-machines/${machine}/alerts`, body)).data.data,
  update: async (org: string, machine: string, id: string, body: MachineAlertBody) => (await api.put<{ data: MachineAlert }>(`${base(org)}/virtual-machines/${machine}/alerts/${id}`, body)).data.data,
  remove: async (org: string, machine: string, id: string) => { await api.delete(`${base(org)}/virtual-machines/${machine}/alerts/${id}`) },
}
