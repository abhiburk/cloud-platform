import { useQuery } from '@tanstack/vue-query'
import { computed, type Ref } from 'vue'

import { api } from '@/lib/api'
import type { Money } from '@/lib/onboarding'

/** What the organization can spend, as CloudBill reports it (GET …/billing/balance). */
export interface Balance {
  payment_model: 'prepaid' | 'postpaid'
  currency: string
  /** Compared with CloudBill's own thresholds on the server: ok, low, or critical (about to stop being ready). */
  level: 'ok' | 'low' | 'critical'
  wallet: { available: Money; cash: Money; reserved: Money; minimum_balance: Money | null; low_balance_threshold: Money | null; minimum_top_up: Money } | null
  credit: { limit: Money | null; used: Money | null; available: Money | null; over_limit: boolean } | null
}

export const billingApi = {
  balance: async (org: string) => (await api.get<{ data: Balance }>(`/api/v1/organizations/${org}/billing/balance`)).data.data,
}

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
