<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { BadgePercent, Gift, Ticket } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import StatusBadge from '@/components/compute/StatusBadge.vue'
import FormField from '@/components/forms/FormField.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/skeleton'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { dateTimeText } from '@/lib/dates'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/**
 * Coupons, discounts and promotional credits (docs/OPEN_ITEMS.md #9): CloudBill keeps and applies them on invoices,
 * before tax; here the customer redeems a code and sees what they have.
 */
interface Discount {
  id: string
  status: string
  currency: string
  coupon_code: string | null
  starts_at: string
  ends_at: string | null
  periods_remaining: number | null
  times_applied: number
  discount: { name: string; description: string | null; kind: 'percentage' | 'fixed_amount'; percent_off: string | null; amounts: Record<string, string>; duration: 'once' | 'repeating' | 'forever'; duration_periods: number | null } | null
}
interface Credit { id: string; amount: string; remaining: string; currency: string; reason: string; expires_at: string | null; status: string }

const auth = useAuth()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
const base = computed(() => `/api/v1/organizations/${org.value}/billing`)
const { data, error } = useQuery({
  queryKey: computed(() => ['offers', org.value]),
  queryFn: async () => (await api.get<{ data: { discounts: Discount[]; credits: Credit[] } }>(`${base.value}/offers`)).data.data,
})

const code = ref('')
const codeError = ref('')
const busy = ref(false)
async function redeem(): Promise<void> {
  busy.value = true
  codeError.value = ''
  try {
    const applied = (await api.post<{ data: Discount }>(`${base.value}/coupons`, { code: code.value.trim() })).data.data
    toast.success(`${applied.discount?.name ?? 'Discount'} added`, { description: 'It applies from your next invoice, before tax.' })
    code.value = ''
    await queries.invalidateQueries({ queryKey: ['offers', org.value] })
  } catch (e) {
    codeError.value = fieldErrors(e)?.code ?? errorMessage(e)
  } finally {
    busy.value = false
  }
}

// What a discount gives, in words: "20% off" / "₹500 off", then how long.
function what(d: Discount): string {
  const t = d.discount
  if (!t) return 'Discount'
  const off = t.kind === 'percentage' ? `${Number((Number(t.percent_off ?? 0) * 100).toFixed(2))}% off` : `${formatMoney(t.amounts[d.currency] ?? '0', d.currency)} off`
  return `${off} ${t.duration === 'once' ? 'on one invoice' : t.duration === 'forever' ? 'on every invoice' : `for ${t.duration_periods} invoices`}`
}
function left(d: Discount): string | null {
  if (d.status !== 'active') return d.ends_at ? `Ended ${dateTimeText(d.ends_at)}` : null
  if (d.discount?.duration === 'repeating' && d.periods_remaining !== null) return `${d.periods_remaining} invoice${d.periods_remaining === 1 ? '' : 's'} left`
  if (d.discount?.duration === 'once') return d.times_applied ? 'Used' : 'On your next invoice'
  return d.ends_at ? `Until ${dateTimeText(d.ends_at)}` : 'No end date'
}
const active = computed(() => (data.value?.discounts ?? []).filter((d) => d.status === 'active'))
const past = computed(() => (data.value?.discounts ?? []).filter((d) => d.status !== 'active'))
const credits = computed(() => data.value?.credits ?? [])
const used = (c: Credit) => Math.max(0, Math.min(100, 100 - (Number(c.remaining) / Math.max(Number(c.amount), 0.01)) * 100))
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Discounts & credits" description="Coupons you've redeemed and credits you've been given. Both come off your invoices before tax." />

    <form v-if="auth.can('billing.manage')" class="flex flex-col gap-4 rounded-[22px] border bg-card p-6" @submit.prevent="redeem">
      <SectionHeader title="Redeem a coupon" hint="Enter the code exactly as you received it; capitals don't matter." />
      <div class="flex flex-col gap-2 sm:flex-row sm:items-start">
        <FormField id="coupon-code" label="Coupon code" :error="codeError" class="min-w-0 flex-1 sm:max-w-sm">
          <Input id="coupon-code" v-model="code" maxlength="50" autocomplete="off" spellcheck="false" class="h-10 font-mono uppercase" placeholder="WELCOME500" :aria-invalid="!!codeError" />
        </FormField>
        <Button type="submit" class="h-10 sm:mt-7" :disabled="busy || !code.trim()"><Ticket class="size-4" aria-hidden="true" />{{ busy ? 'Applying…' : 'Apply' }}</Button>
      </div>
    </form>

    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!data" class="h-48 rounded-[22px]" />
    <template v-else>
      <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
        <SectionHeader title="Discounts" :hint="active.length ? 'Applied to your invoices automatically, in order.' : 'None active right now.'" />
        <ul v-if="active.length || past.length" class="divide-y">
          <li v-for="d in [...active, ...past]" :key="d.id" class="flex gap-3 py-3" :class="d.status === 'active' ? '' : 'opacity-70'">
            <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-secondary text-primary"><BadgePercent class="size-5" aria-hidden="true" /></span>
            <span class="flex min-w-0 flex-1 flex-col gap-1.5 sm:flex-row sm:items-center sm:gap-4">
              <span class="min-w-0 flex-1">
                <span class="block font-semibold">{{ d.discount?.name ?? 'Discount' }}</span>
                <span class="block text-[13px] text-muted-foreground">{{ what(d) }}<template v-if="d.coupon_code"> · code <span class="font-mono">{{ d.coupon_code }}</span></template> · from {{ dateTimeText(d.starts_at) }}</span>
              </span>
              <span class="flex items-center gap-3">
                <span class="text-[13px] text-muted-foreground">{{ left(d) }}</span>
                <StatusBadge :status="d.status === 'active' ? 'implemented' : 'void'" />
              </span>
            </span>
          </li>
        </ul>
      </section>

      <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
        <SectionHeader title="Promotional credits" hint="Used before your wallet or card on each invoice, earliest expiry first. Not refundable." />
        <ul v-if="credits.length" class="divide-y">
          <li v-for="c in credits" :key="c.id" class="flex flex-col gap-2 py-3 sm:flex-row sm:items-center sm:gap-4">
            <span class="flex items-center gap-3 sm:flex-1">
              <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-secondary text-primary"><Gift class="size-5" aria-hidden="true" /></span>
              <span class="min-w-0">
                <span class="block font-semibold">{{ c.reason }}</span>
                <span class="block text-[13px] text-muted-foreground">{{ formatMoney(c.amount, c.currency) }} given<template v-if="c.expires_at"> · {{ c.status === 'expired' ? 'expired' : 'expires' }} {{ dateTimeText(c.expires_at) }}</template></span>
              </span>
            </span>
            <span class="flex flex-col gap-1 sm:w-56">
              <span class="flex justify-between text-[13px]"><span class="text-muted-foreground">Left</span><span class="font-mono font-semibold">{{ formatMoney(c.remaining, c.currency) }}</span></span>
              <span class="h-1.5 overflow-hidden rounded-full bg-muted" role="meter" :aria-label="`${c.reason} used`" :aria-valuenow="Math.round(used(c))" aria-valuemin="0" aria-valuemax="100">
                <span class="block h-1.5 rounded-full bg-primary" :style="{ width: `${100 - used(c)}%` }" />
              </span>
            </span>
          </li>
        </ul>
        <p v-else class="text-sm text-muted-foreground">No promotional credits.</p>
      </section>
    </template>
  </div>
</template>
