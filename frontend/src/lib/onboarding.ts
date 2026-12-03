import { api } from '@/lib/api'

export interface TaxIdType { type: string; label: string; format: string; example: string }
export interface CountryRules {
  code: string
  name: string
  subdivisions: { code: string; name: string }[]
  subdivision_required: boolean
  tax_id_required_for_business: boolean
  tax_id_types: TaxIdType[]
}
export interface Requirements {
  countries: CountryRules[]
  payment_models: ('prepaid' | 'postpaid')[]
  currencies: string[]
  default_legal_entity: boolean
  settings: Record<string, unknown>
}
/** Billing details on record in CloudBill (after setup). */
export interface BillingDetails {
  customer_type: 'business' | 'individual' | null
  country_code: string | null
  currency: string | null
  payment_model: 'prepaid' | 'postpaid' | null
  customer: { legal_name: string | null; email: string | null }
  address: { line1: string | null; line2: string | null; city: string | null; region: string | null; subdivision_code: string | null; postal_code: string | null } | null
  tax_id: { type: string; value: string } | null
}

export type Next =
  | 'billing_details' | 'verification' | 'verification_pending' | 'add_funds' | 'payment_method'
  | 'approval' | 'postpaid_rejected' | 'blocked' | 'checking' | 'ready' | 'paused'
export interface OnboardingState {
  set_up: boolean
  next: Next
  ready_for_service: boolean
  /** Setup was finished once; an empty wallet later is "add funds", not setup again. */
  onboarded: boolean
  readiness_reason: string | null
  customer_type: 'business' | 'individual' | null
  payment_model: 'prepaid' | 'postpaid' | null
  currency: string | null
  verification_applies: boolean
  verification: { status: 'pending' | 'verified' | 'rejected'; method: string; note: string | null; checked_at: string } | null
  minimum_top_up: string | null
  starting_credit_limit: string | null
  payment_method_required: boolean
  postpaid_requires_approval: boolean
  simulation_available: boolean
}

const base = (org: string) => `/api/v1/organizations/${org}/billing`
export const onboardingApi = {
  requirements: async (org: string) => (await api.get<{ data: Requirements }>(`${base(org)}/requirements`)).data.data,
  state: async (org: string) => (await api.get<{ data: OnboardingState }>(`${base(org)}/onboarding`)).data.data,
  details: async (org: string) => (await api.get<{ data: BillingDetails }>(`${base(org)}/details`)).data.data,
  updateDetails: async (org: string, body: unknown) => (await api.patch<{ data: BillingDetails }>(`${base(org)}/details`, body)).data.data,
  setUp: async (org: string, body: unknown) => (await api.post<{ data: OnboardingState }>(`${base(org)}/setup`, body)).data.data,
  verify: async (org: string, body: unknown) => (await api.post<{ data: OnboardingState }>(`${base(org)}/verification`, body)).data.data,
  topUpLink: async (org: string, amount: string) =>
    (await api.post<{ data: { url: string; amount: Money; tax: Money | null; total: Money } }>(`${base(org)}/top-up-link`, { amount })).data.data,
  paymentMethodLink: async (org: string, type: 'card' | 'upi_autopay') => (await api.post<{ data: { url: string } }>(`${base(org)}/payment-method-link`, { type })).data.data,
  paymentModel: async (org: string, payment_model: 'prepaid' | 'postpaid') => (await api.post<{ data: OnboardingState }>(`${base(org)}/payment-model`, { payment_model })).data.data,
  simulateSavedCard: async (org: string) => (await api.post<{ data: OnboardingState }>(`${base(org)}/simulate-payment`)).data.data,
}

export interface Money { amount: string; currency: string }

/** ₹2,360.00 — money arrives from CloudBill as decimal strings; formatting only, never arithmetic. */
export function formatMoney(amount: string, currency: string): string {
  const [whole = '0', fraction = '00'] = amount.split('.')
  const grouped = currency === 'INR' ? whole.replace(/(\d)(?=(\d\d)+\d$)/g, '$1,') : whole.replace(/\B(?=(\d{3})+(?!\d))/g, ',')
  const symbol = ({ INR: '₹', USD: '$', EUR: '€', GBP: '£' } as Record<string, string>)[currency] ?? `${currency} `
  // At least two decimals; more only when CloudBill's amount has them (a ₹0.011 per GB-hour rate), never cut.
  const decimals = fraction.replace(/0+$/, '').padEnd(2, '0')
  return `${symbol}${grouped}.${decimals}`
}

/** Does the tenant ask this customer for an identity check? Mirrors CloudBill's `customers.verification_required`. */
export function verificationApplies(setting: unknown, type: string | null, model: string | null): boolean {
  return setting === 'all' || (setting === 'postpaid' && model === 'postpaid') || (setting === 'business' && type === 'business')
}

export interface Step { key: string; title: string; hint: string }

/** The steps this customer will see, from the choices made so far (the server's `next` decides where they are). */
export function stepsFor(requirements: Requirements | undefined, type: string | null, model: string | null, settings: Record<string, unknown> = {}): Step[] {
  const steps: Step[] = [{ key: 'billing_details', title: 'Billing profile', hint: 'for your invoices' }]
  if (verificationApplies(requirements?.settings['customers.verification_required'] ?? settings['customers.verification_required'], type, model)) {
    steps.push({ key: 'verification', title: 'Verify identity', hint: 'a quick check' })
  }
  if (model === 'postpaid') {
    if (requirements?.settings['billing_accounts.postpaid_requires_approval'] === true) steps.push({ key: 'approval', title: 'Account review', hint: 'by our team' })
    if (requirements?.settings['billing_accounts.postpaid_requires_payment_method'] === true) steps.push({ key: 'payment_method', title: 'Save a card', hint: 'charged on each invoice' })
  } else {
    steps.push({ key: 'add_funds', title: 'Add funds', hint: 'first wallet top-up' })
  }
  steps.push({ key: 'ready', title: 'Ready', hint: 'launch your first machine' })
  return steps
}

/** Shows an error at the top of the page: scroll there so it is seen before anything else. */
export function scrollToTop(): void {
  window.scrollTo({ top: 0, behavior: 'smooth' })
}
