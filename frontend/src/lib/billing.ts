import { useQuery } from '@tanstack/vue-query'
import { computed, type Ref } from 'vue'

import { api } from '@/lib/api'
import type { Money } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/** What the organization can spend, as CloudBill reports it (GET …/billing/balance). */
export interface Balance {
  payment_model: 'prepaid' | 'postpaid'
  currency: string
  /** Compared with CloudBill's own thresholds on the server: ok, low, or critical (about to stop being ready). */
  level: 'ok' | 'low' | 'critical'
  wallet: { available: Money; cash: Money; reserved: Money; minimum_balance: Money | null; low_balance_threshold: Money | null; low_balance_threshold_custom?: boolean; minimum_top_up: Money } | null
  credit: { limit: Money | null; used: Money | null; available: Money | null; over_limit: boolean } | null
  /** Trial credit left (CloudBill ADR-0060): charges use it before the wallet. */
  trial: { amount: string; currency: string; expires_at: string | null } | null
}

/** An invoice as the portal shows it (CloudBill's figures, never recalculated). Drafts are never listed. */
export interface Invoice {
  id: string
  /** The billing account's time zone: periods and dates are shown in it, as on the PDF. */
  timezone: string
  number: string | null
  status: 'open' | 'paid' | 'void' | 'uncollectible'
  kind: string | null
  currency: string
  period: { start: string; end: string; start_date?: string; end_date?: string } | null
  issue_date: string | null
  due_date: string | null
  paid_at: string | null
  subtotal: Money
  discount_total: Money
  tax_total: Money
  total: Money
  prepaid_settled: Money
  promotional_credit: Money
  amount_paid: Money
  amount_credited: Money
  amount_due: Money
}

export interface InvoiceDetail extends Invoice {
  lines: {
    description: string; type: string | null; period: { start: string; end: string; start_date?: string; end_date?: string } | null; quantity: string | null; unit_amount: string | null
    amount: string; discount: string; tax: string; total: string; taxes: { name: string; amount: string }[]
    /** What part of its resource the line bills (machine, public_ipv4, licence, volume, network), and its group's key */
    part: string | null; group: string
  }[]
  /** TDS the customer deducted on this invoice (India), and whether more can be recorded (an open invoice of a business). */
  tax_withholdings: { id: string; amount: Money; section: string | null; deducted_on: string; status: 'claimed' | 'certificate_received' | 'reversed'; certificate_number: string | null; certificate_received_on: string | null }[]
  tds_available: boolean
  /** The lines by resource (a machine with its IPv4 and licence, a volume, a network) with its project; "other" last. */
  groups: { key: string; kind: 'machine' | 'volume' | 'network' | 'service' | 'kubernetes' | 'bucket' | 'autoscale' | 'other'; id: string | null; name: string | null; project: { id: string; name: string } | null; amount: string; total: string; lines: number[] }[]
  taxes: { name: string; taxable: string; amount: string }[]
  tax_status: string | null
  seller: { legal_name?: string; trade_name?: string | null; address_line1?: string; city?: string; country_code?: string; tax_id?: string | { type?: string; value?: string } | null } | null
  buyer: { legal_name?: string; email?: string; tax_id?: string | { type?: string; value?: string } | null; address?: { line1?: string; city?: string; postal_code?: string | null; country_code?: string } } | null
  credit_notes: { id: string; number: string | null; reason: string | null; total: string | null; issued_at: string | null }[]
}

/** Since the last invoice, before tax, per machine (with its IPv4 and licence), volume and network (CloudBill's estimate). */
/** What an hourly wallet charge paid for (CloudBill ADR-0062), and how much trial credit and cash covered it. */
export interface ChargeBreakdown { items: { description: string; amount: Money }[]; promotional: Money | null; cash: Money | null }
/** A trial (promotional) credit and where it went, newest use first. */
export interface TrialCredit { id: string; kind: string | null; reason: string | null; status: string | null; expires_at: string | null; amount: Money; remaining: Money
  uses: { amount: Money; used_at: string | null; items: ChargeBreakdown['items']; invoice_id: string | null }[] }

export interface Spend {
  as_of: string | null
  currency: string
  total: Money
  other: Money
  resources: { kind: 'machine' | 'volume' | 'network' | 'service' | 'kubernetes' | 'bucket' | 'autoscale' | 'other'; id: string; name: string | null; project_id: string | null; amount: Money; parts: { part: string; amount: string }[] }[]
  projects: { id: string; name: string; amount: Money }[]
}

/** A part's name: a machine's add-on is "addon:<id>" in costs. */
export const partLabel = (part: string) => partText[part] ?? (part.startsWith('addon') ? 'Add-on' : part.startsWith('node:') ? 'Kubernetes node' : part.startsWith('disk:') ? 'Kubernetes node disk' : part)
export const partText: Record<string, string> = { cluster: 'Kubernetes cluster', bucket: 'Object storage', machine: 'Machine', public_ipv4: 'Public IPv4', licence: 'Licence', addon: 'Add-on', volume: 'Volume', network: 'Network', service: 'Service' }

/** What a billing document is: a top-up's tax invoice, a usage statement (prepaid usage; not a tax invoice), an instalment, or an invoice. */
export const documentKind: Record<string, string> = { prepayment: 'Top-up · tax invoice', statement: 'Usage statement · not a tax invoice', installment: 'Instalment', periodic: 'Invoice' }

export interface BillingOverview {
  balance: Balance
  /** Prepaid only: charges since the last invoice (estimated) and how much the wallet has paid of them. */
  accruing: { estimated: Money; charged: Money } | null
  /** Everything since the last invoice, before tax (prepaid and pay later). */
  unbilled: Money
  due: { count: number; amount: Money }
  recent_invoices: Invoice[]
  /** The overview page's other parts, in the same answer; null when CloudBill couldn't answer for that part. */
  months: { timezone: string; this: CostMonth | null; last: CostMonth | null } | null
  spend: Spend
  terms: Term[] | null
  budget: { amount: Money | null; spend: Money } | null
  offers: { discounts: { id: string; status: string; coupon_code: string | null; periods_remaining: number | null; discount: { name: string; duration: string } | null }[]; credits: { id: string; remaining: string; currency: string; reason: string; status: string }[] } | null
  /** Prepaid: the wallet's latest movements. */
  wallet_activity: WalletTransaction[] | null
  /** Prepaid: running cost from the wallet's hourly usage charges in the last 24 hours (their median), and a day of it. */
  running: { hourly: Money; daily: Money; hours: number } | null
}

export interface Payment {
  id: string
  status: string
  purpose: string | null
  method: string | null
  amount: Money
  refunded: Money
  unallocated: Money
  reference: string | null
  failure: string | null
  paid_at: string | null
  created_at?: string | null
  applied_to: { kind: 'invoice' | 'wallet' | 'debit_note'; invoice_id: string | null; invoice_number: string | null; amount: Money }[]
}

/** The Payments page's totals (CloudBill's payments, added up exactly on the server). */
export interface PaymentsSummary { currency: string; paid_this_month: Money; paid_this_month_count: number; last: Payment | null; failed_30_days: number; refunded: Money }

export interface PaymentMethod {
  id: string
  type: 'card' | 'upi_autopay' | 'emandate' | string
  brand: string | null
  last4: string | null
  expiry_month: number | null
  expiry_year: number | null
  mandate: { max_amount: Money; expires_at: string | null } | null
  is_default: boolean
  added_at: string | null
}

export interface WalletTransaction {
  id: string
  type: string
  amount: Money
  balance_after: Money
  description: string | null
  occurred_at: string
  reverses: string | null
}

/** Plain words for CloudBill's wallet movements. */
export const walletTypeText: Record<string, string> = {
  top_up: 'Funds added', charge: 'Usage charged', charge_release: 'Charge given back', debit: 'Paid an invoice', capture: 'Held amount charged',
  refund: 'Refunded to you', adjustment_credit: 'Credit added', adjustment_debit: 'Adjustment', reversal: 'Reversed',
}

/** Plain words for payment methods and statuses. */
export const methodText: Record<string, string> = { gateway: 'Online', card: 'Card', upi: 'UPI', netbanking: 'Netbanking', bank_transfer: 'Bank transfer', wallet: 'Wallet', cash: 'Cash', cheque: 'Cheque' }

const org$ = (org: string) => `/api/v1/organizations/${org}`

/** A fixed term (monthly, yearly) by resource: a machine's instance, IPv4 and licence share one. Amounts before tax. */
export interface Term {
  key: string
  kind: 'machine' | 'volume' | 'network' | 'service' | 'other'
  id: string | null
  name: string | null
  project: { id: string; name: string } | null
  cycle: string | null
  period: { start: string; end: string; start_date?: string; end_date?: string } | null
  renews_at: string | null
  ends_at: string | null
  charged: Money
  next_amount: Money
  parts: { part: string | null; cycle: string | null; renews_at: string | null; next_amount: Money | null }[]
  /** A billing change the customer scheduled for the end of the term (machines). */
  switch: { to: string; at: string | null } | null
  /** Yearly, paid monthly: the year's commitment (a machine's parts added up). */
  commitment: Commitment | null
}

/** A year paid monthly (CloudBill's commitment): instalments so far, the next one, the rules, and what leaving now costs. Before tax. */
export interface Commitment {
  term: { start: string; end: string } | null
  total: Money | null
  installments: { count: number; invoiced: number; next: { due_at: string | null; amount: Money | null } | null }
  auto_renew: boolean
  downgrade: 'keep_commitment' | 'term_end' | 'reduce' | null
  early_termination: string | null
  early_termination_fee_now: Money | null
}

/** Something the organization has bought and is billed for now: a machine (with its IPv4 and licence), volume, network or plan. Before tax. */
export interface Subscription {
  key: string
  kind: 'machine' | 'volume' | 'network' | 'addon' | 'service' | 'kubernetes' | 'autoscale' | 'other'
  /** An add-on's machine. */
  machine_id?: string
  id: string | null
  name: string | null
  project: { id: string; name: string } | null
  status: string
  /** hourly, monthly or annual */
  billing: string | null
  /** Yearly, in 12 monthly instalments. */
  paid_monthly: boolean
  since: string | null
  /** When the resource was created (null: a plan CloudBill bills without a portal resource). */
  created_at: string | null
  /** When it stopped being billed (the "Ended" filter). */
  ended_at: string | null
  details: string[]
  term: Pick<Term, 'cycle' | 'period' | 'renews_at' | 'ends_at' | 'charged' | 'next_amount' | 'switch' | 'commitment'> | null
  /** Run up since the last invoice (CloudBill's estimate). */
  so_far: Money | null
}

/** A month's costs before tax, by kind and project; the current month is CloudBill's estimate so far. */
export type CostKind = 'compute' | 'storage' | 'network' | 'licences' | 'services' | 'other'
export interface CostMonth { month: string; estimate: boolean; total: string; kinds: Record<CostKind, string>; projects: { id: string | null; name: string | null; amount: string }[] }
export interface CostHistory { currency: string; timezone: string; months: CostMonth[] }

export const billingApi = {
  costs: async (org: string) => (await api.get<{ data: CostHistory }>(`${org$(org)}/billing/costs`)).data.data,
  subscriptions: async (org: string) => (await api.get<{ data: Subscription[] }>(`${org$(org)}/subscriptions`)).data.data,
  terms: async (org: string) => (await api.get<{ data: Term[] }>(`${org$(org)}/billing/terms`)).data.data,
  balance: async (org: string) => (await api.get<{ data: Balance }>(`${org$(org)}/billing/balance`)).data.data,
  spend: async (org: string) => (await api.get<{ data: Spend }>(`${org$(org)}/billing/spend`)).data.data,
  overview: async (org: string) => (await api.get<{ data: BillingOverview }>(`${org$(org)}/billing/overview`)).data.data,
  invoices: async (org: string, status: string | null, cursor: string | null, type: 'tax' | 'statements' = 'tax', q = '') =>
    (await api.get<{ data: Invoice[]; next_cursor: string | null }>(`${org$(org)}/invoices`, { params: { status: status || undefined, cursor: cursor || undefined, type, q: q || undefined } })).data,
  payments: async (org: string, cursor: string | null, q = '', status = '') =>
    (await api.get<{ data: Payment[]; next_cursor: string | null }>(`${org$(org)}/payments`, { params: { cursor: cursor || undefined, q: q || undefined, status: status || undefined } })).data,
  paymentsSummary: async (org: string) =>
    (await api.get<{ data: PaymentsSummary }>(`${org$(org)}/payments/summary`, { params: { timezone: Intl.DateTimeFormat().resolvedOptions().timeZone } })).data.data,
  walletBreakdown: async (org: string, id: string) => (await api.get<{ data: ChargeBreakdown }>(`${org$(org)}/wallet-transactions/${id}/breakdown`)).data.data,
  trialCredits: async (org: string) => (await api.get<{ data: TrialCredit[] }>(`${org$(org)}/trial-credits`)).data.data,
  walletTransactions: async (org: string, cursor: string | null) =>
    (await api.get<{ data: WalletTransaction[]; next_cursor: string | null }>(`${org$(org)}/wallet-transactions`, { params: { cursor: cursor || undefined } })).data,
  paymentMethods: async (org: string) => (await api.get<{ data: PaymentMethod[] }>(`${org$(org)}/payment-methods`)).data.data,
  addPaymentMethod: async (org: string, type: 'card' | 'upi_autopay') => (await api.post<{ data: { url: string } }>(`${org$(org)}/payment-methods`, { type })).data.data,
  makeDefault: async (org: string, id: string) => (await api.post<{ data: PaymentMethod }>(`${org$(org)}/payment-methods/${id}/make-default`)).data.data,
  removePaymentMethod: async (org: string, id: string) => { await api.delete(`${org$(org)}/payment-methods/${id}`) },
  invoice: async (org: string, id: string) => (await api.get<{ data: InvoiceDetail }>(`${org$(org)}/invoices/${id}`)).data.data,
  payLink: async (org: string, id: string) => (await api.post<{ data: { url: string } }>(`${org$(org)}/invoices/${id}/payment-link`)).data.data,
  /** Saves the PDF (fetched with the session, so it never needs a token in a URL). */
  downloadPdf: async (org: string, id: string, filename: string, creditNote?: string) => {
    saveBlob((await api.get<Blob>(`${org$(org)}/invoices/${id}/pdf`, { params: { credit_note: creditNote }, responseType: 'blob' })).data, filename)
  },
  debitNotes: async (org: string) => (await api.get<{ data: DebitNote[] }>(`${org$(org)}/debit-notes`)).data.data,
  debitNotePayLink: async (org: string, id: string) => (await api.post<{ data: { url: string } }>(`${org$(org)}/debit-notes/${id}/payment-link`)).data.data,
  downloadDebitNotePdf: async (org: string, id: string, filename: string) => {
    saveBlob((await api.get<Blob>(`${org$(org)}/debit-notes/${id}/pdf`, { responseType: 'blob' })).data, filename)
  },
}

function saveBlob(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob)
  const a = Object.assign(document.createElement('a'), { href: url, download: `${filename.replace(/[^\w.-]+/g, '-')}.pdf` })
  a.click()
  setTimeout(() => URL.revokeObjectURL(url), 1000)
}

/** An extra charge added to an issued invoice, payable by its own due date (GET …/debit-notes). */
export interface DebitNote {
  id: string
  number: string | null
  invoice_id: string | null
  invoice_number: string | null
  status: string
  reason: string | null
  issue_date: string | null
  due_date: string | null
  total: Money
  amount_due: Money
  paid_at: string | null
  timezone: string
}

export { billingDate, dateText, periodText } from '@/lib/dates'

/** The balance, shared by the dashboard, the top bar and Add funds (one request, one cache entry per organization). */
export function useBalance(org: Ref<string | undefined>, enabled: Ref<boolean>) {
  return useQuery({
    queryKey: computed(() => ['billing-balance', org.value]),
    queryFn: () => billingApi.balance(org.value!),
    enabled: computed(() => enabled.value && !!org.value),
    staleTime: 30_000,
    retry: false,
  })
}

/** Text colour for a balance level. */
export const levelClass = (level: Balance['level'] | undefined) =>
  level === 'critical' ? 'text-destructive' : level === 'low' ? 'text-warning-foreground' : 'text-foreground'

/** Spend since the last invoice, shared by the dashboard and every resource page (one request a minute). */
export function useSpend(org: Ref<string | undefined>, enabled: Ref<boolean>) {
  return useQuery({
    queryKey: computed(() => ['billing-spend', org.value]),
    queryFn: () => billingApi.spend(org.value!),
    enabled: computed(() => enabled.value && !!org.value),
    staleTime: 60_000,
    retry: false,
  })
}

/** CloudBill's enforcement as it touches the organization (GET …/billing/account-status). */
export interface AccountStatus {
  state: 'active' | 'at_risk' | 'restricted' | 'suspended' | 'closing'
  /** CloudBill's trigger: invoice_overdue, wallet_negative_balance, wallet_low_balance, credit_limit_exceeded */
  reason: string | null
  since: string | null
  /** The next, worse step and when it is due. */
  next: { action: 'restrict' | 'suspend' | 'terminate'; at: string } | null
}

/** Shared by the banner on every page and the buttons it disables (one request a minute per organization). */
export function useAccountStatus() {
  const auth = useAuth()
  const org = computed(() => auth.organization?.id)
  const query = useQuery({
    queryKey: computed(() => ['account-status', org.value]),
    queryFn: async () => (await api.get<{ data: AccountStatus }>(`/api/v1/organizations/${org.value}/billing/account-status`)).data.data,
    enabled: computed(() => !!org.value),
    staleTime: 60_000,
    refetchInterval: 120_000,
    retry: false,
  })
  /** Restricted, suspended or closing: nothing can be created or started. */
  const blocked = computed(() => ['restricted', 'suspended', 'closing'].includes(query.data.value?.state ?? ''))

  return { status: query.data, blocked }
}

/** Why, said for the customer, and where to settle it. */
export function accountStatusCause(reason: string | null): { text: string; action: string; to: string } {
  switch (reason) {
    case 'invoice_overdue': return { text: 'an invoice is overdue', action: 'Pay invoices', to: '/billing/invoices' }
    case 'wallet_negative_balance': return { text: 'your wallet is below zero', action: 'Add funds', to: '/billing/add-funds' }
    case 'wallet_low_balance': return { text: 'your wallet is low', action: 'Add funds', to: '/billing/add-funds' }
    case 'credit_limit_exceeded': return { text: 'what you owe is over your credit limit', action: 'Pay invoices', to: '/billing/invoices' }
    default: return { text: 'there is an unpaid balance', action: 'Go to billing', to: '/billing' }
  }
}

/** What the next step does, for "… on 23 Dec, 00:00". */
export const accountNextText = { restrict: 'Creating and starting resources will be paused', suspend: 'Your machines will be stopped', terminate: 'Your account will be closed' } as const

/** How the current organization pays (prepaid wallet or pay later), when the member may see billing; else undefined. */
export function usePaymentModel() {
  const auth = useAuth()
  const { data } = useBalance(computed(() => auth.organization?.id), computed(() => auth.can('billing.view')))
  return computed(() => data.value?.payment_model)
}
