<script setup lang="ts">
import { cycleLabel, paidMonthlyLabel } from '@/lib/compute'
import { useQuery } from '@tanstack/vue-query'
import { Plus, ReceiptText, Wallet } from 'lucide-vue-next'
import { computed } from 'vue'
import { RouterLink } from 'vue-router'

import PageHeader from '@/components/layout/PageHeader.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { accountStatusCause, billingApi, partLabel, useAccountStatus, walletTypeText, type CostKind, type Term } from '@/lib/billing'
import { dateText, dateTimeShort, dateTimeText } from '@/lib/dates'
import { addAmounts, fromPaise, paise } from '@/lib/money'
import { formatMoney, type Money } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/**
 * Billing overview: a top card for how the account pays (prepaid: the wallet and how long it lasts; pay later: what is
 * owed and the credit left), four numbers (since the last invoice, this month, the daily average, the budget), then where
 * the money goes and what comes next beside the latest activity (wallet movements, or invoices for pay later), offers
 * and the account. Every figure is CloudBill's; only averages are worked out here, in paise, never floats.
 */
const auth = useAuth()
const org = computed(() => auth.organization!.id)
const allowed = computed(() => auth.can('billing.view'))
// One request: the server gathers every part (and calls CloudBill one call after another).
const { data, error } = useQuery({ queryKey: computed(() => ['billing-overview', org.value]), queryFn: () => billingApi.overview(org.value), enabled: allowed })
const prepaid = computed(() => data.value?.balance.payment_model === 'prepaid')
const { status: accountStatus } = useAccountStatus()
const statusText = { active: 'Active', at_risk: 'Active · action needed', restricted: 'Restricted', suspended: 'Suspended', closing: 'Being closed' } as const
const spend = computed(() => data.value?.spend)
const terms = computed(() => data.value?.terms)
const budget = computed(() => data.value?.budget)
const offers = computed(() => data.value?.offers)

const currency = computed(() => data.value?.balance.currency ?? 'INR')
const m = (value: string | null | undefined) => formatMoney(value ?? '0', currency.value)

const amount = fromPaise
const abs = (p: bigint) => (p < 0n ? -p : p)

// This month so far (CloudBill's estimate) and last month, from the cost history; the day of the month in the account's time zone.
const thisMonth = computed(() => data.value?.months?.this ?? undefined)
const lastMonth = computed(() => data.value?.months?.last ?? undefined)
const dayOfMonth = computed(() => Number(new Intl.DateTimeFormat('en-GB', { day: 'numeric', timeZone: data.value?.months?.timezone || undefined }).format(new Date())) || 1)
// A day: prepaid, what running costs (hourly usage, last 24 hours: fixed terms are listed under Coming up); pay later, this month's average.
const perDay = computed(() => (data.value?.running ? paise(data.value.running.daily.amount) : thisMonth.value ? paise(thisMonth.value.total) / BigInt(dayOfMonth.value) : null))
const change = computed(() => {
  if (!thisMonth.value || !lastMonth.value || paise(lastMonth.value.total) === 0n) return null
  return Number(((paise(thisMonth.value.total) - paise(lastMonth.value.total)) * 100n) / paise(lastMonth.value.total))
})
// Prepaid: how long the wallet lasts at that running cost.
const wallet = computed(() => data.value?.balance.wallet ?? null)
const trial = computed(() => data.value?.balance.trial ?? null)
// What charges can come from: the wallet, and before it any trial credit left.
const spendable = computed(() => (wallet.value ? addAmounts([wallet.value.available.amount, trial.value?.amount ?? '0']) : null))
const daysLeft = computed(() => (spendable.value !== null && perDay.value && perDay.value > 0n ? Number(paise(spendable.value) / perDay.value) : null))
const lastsUntil = computed(() => (daysLeft.value === null ? null : new Date(Date.now() + daysLeft.value * 86_400_000).toISOString()))
// Pay later: the credit used.
const credit = computed(() => data.value?.balance.credit ?? null)
const creditUsed = computed(() => (credit.value?.limit && credit.value.used && paise(credit.value.limit.amount) > 0n ? Number((paise(credit.value.used.amount) * 100n) / paise(credit.value.limit.amount)) : null))
const budgetShare = computed(() => (budget.value?.amount && paise(budget.value.amount.amount) > 0n ? Number((paise(budget.value.spend.amount) * 100n) / paise(budget.value.amount.amount)) : null))

// Where this month's money goes: by kind (stacked bar), then the top spenders since the last invoice.
const kinds: { key: CostKind; label: string; color: string }[] = [
  { key: 'compute', label: 'Virtual machines', color: 'var(--series-1)' },
  { key: 'storage', label: 'Storage', color: 'var(--series-2)' },
  { key: 'network', label: 'Networks and IPs', color: 'var(--series-3)' },
  { key: 'licences', label: 'Licences', color: 'var(--series-4)' },
  { key: 'services', label: 'Add-ons & services', color: 'var(--series-5)' },
  { key: 'other', label: 'Other', color: 'var(--series-other)' },
]
const split = computed(() => {
  const month = thisMonth.value
  if (!month || paise(month.total) === 0n) return []
  return kinds.map((k) => ({ ...k, amount: month.kinds[k.key] ?? '0', share: Number((paise(month.kinds[k.key]) * 1000n) / paise(month.total)) / 10 })).filter((k) => k.share > 0)
})
const top = computed(() => [...(spend.value?.resources ?? [])].sort((a, b) => (paise(b.amount.amount) > paise(a.amount.amount) ? 1 : -1)).slice(0, 3))

// The next 45 days: renewals and instalments, by date.
const renewal = (t: Term) => `${t.cycle ? cycleLabel(t.cycle) : 'Fixed term'}${t.parts.length > 1 ? `, with ${t.parts.map((p) => partLabel(p.part ?? '')).filter(Boolean).slice(1).join(', ').toLowerCase()}` : ''}`
const coming = computed(() => {
  const until = Date.now() + 45 * 86_400_000
  const rows: { at: string; what: string; note: string; amount: Money | null }[] = []
  for (const t of terms.value ?? []) {
    const c = t.commitment
    const next = c?.installments.next
    if (c && next?.due_at && Date.parse(next.due_at) <= until) rows.push({ at: next.due_at, what: `${t.name ?? 'Plan'} · instalment ${c.installments.invoiced + 1} of ${c.installments.count}`, note: t.cycle ? paidMonthlyLabel(t.cycle) : 'Paid monthly', amount: next.amount })
    else if (t.renews_at && Date.parse(t.renews_at) <= until) rows.push({ at: t.renews_at, what: `${t.name ?? 'Plan'} renews`, note: renewal(t), amount: t.next_amount })
  }
  return rows.sort((a, b) => a.at.localeCompare(b.at)).slice(0, 5)
})
const activeOffers = computed(() => (offers.value?.discounts ?? []).filter((d) => d.status === 'active'))
const liveCredits = computed(() => (offers.value?.credits ?? []).filter((c) => c.status === 'active' && paise(c.remaining) > 0n))
</script>

<template>
  <div class="flex flex-col gap-5">
    <PageHeader title="Billing">
      <template #description>{{ prepaid ? 'Prepaid: charges come out of your wallet as you go.' : data ? 'Pay later: you get an invoice for what you used.' : 'Your balance, charges and what comes next.' }}</template>
      <template v-if="data" #actions>
        <Button v-if="prepaid" as-child><RouterLink :to="{ name: 'add-funds' }"><Plus class="size-4" aria-hidden="true" />Add funds</RouterLink></Button>
        <Button v-else-if="data.due.count" as-child><RouterLink :to="{ name: 'invoices.index', query: { status: 'open' } }">Pay what's due</RouterLink></Button>
      </template>
    </PageHeader>
    <Alert v-if="!allowed"><AlertDescription>Your role doesn't include billing. Ask an owner or admin.</AlertDescription></Alert>
    <Alert v-else-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <template v-else-if="!data"><Skeleton class="h-44 rounded-[22px]" /><div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4"><Skeleton v-for="i in 4" :key="i" class="h-28 rounded-[22px]" /></div></template>

    <template v-else>
      <!-- The top card: the wallet (prepaid) or what is owed and the credit left (pay later). -->
      <section class="flex flex-wrap items-center gap-6 rounded-[22px] bg-sidebar p-6 text-sidebar-foreground sm:p-7">
        <template v-if="prepaid && wallet">
          <div class="min-w-0 flex-[1_1_280px]">
            <p class="text-[13px]">Wallet balance</p>
            <p class="mt-1 font-mono text-4xl font-bold text-white">{{ m(wallet.available.amount) }}</p>
            <p v-if="trial" class="mt-1 text-sm"><span class="mr-1.5 rounded-full bg-success px-2 py-0.5 text-[12px] font-semibold text-success-foreground">Trial</span>
              <span class="font-mono font-semibold text-white">{{ m(trial.amount) }}</span> of trial credit left<template v-if="trial.expires_at"> until {{ dateTimeText(trial.expires_at) }}</template>, used before your wallet.</p>
            <p class="mt-2 text-sm">
              <template v-if="daysLeft !== null && perDay">At {{ m(amount(perDay)) }} a day for what runs hourly, it lasts about <strong class="text-white">{{ daysLeft }} day{{ daysLeft === 1 ? '' : 's' }}</strong><template v-if="daysLeft > 0">, to {{ dateText(lastsUntil) }}</template>. Renewals come on top.</template>
              <template v-else>Nothing runs hourly right now.</template>
              <template v-if="wallet.low_balance_threshold"> Alert below {{ m(wallet.low_balance_threshold.amount) }}.</template>
            </p>
          </div>
          <div class="flex min-w-0 flex-[1_1_300px] flex-col gap-2">
            <template v-if="daysLeft !== null">
              <div class="flex justify-between text-[13px]"><span>Days left at this rate</span><span class="font-mono">{{ daysLeft }}</span></div>
              <div class="h-2 rounded-full bg-white/15"><div class="h-2 rounded-full" :class="daysLeft < 7 ? 'bg-destructive' : daysLeft < 15 ? 'bg-warning' : 'bg-sidebar-primary'" :style="{ width: `${Math.min(100, (daysLeft / 30) * 100)}%` }" /></div>
            </template>
            <div class="mt-2 flex flex-wrap gap-2">
              <Button as-child variant="secondary"><RouterLink :to="{ name: 'add-funds' }">Add funds</RouterLink></Button>
              <Button as-child variant="outline" class="border-white/30 bg-transparent text-white shadow-none hover:bg-white/10 hover:text-white"><RouterLink :to="{ name: 'wallet-transactions.index' }"><Wallet class="size-4" aria-hidden="true" />Wallet history</RouterLink></Button>
            </div>
          </div>
        </template>
        <template v-else>
          <div class="min-w-0 flex-[1_1_280px]">
            <p class="text-[13px]">To pay</p>
            <p class="mt-1 font-mono text-4xl font-bold text-white">{{ m(data.due.amount.amount) }}</p>
            <p class="mt-2 text-sm">{{ data.due.count ? `${data.due.count} invoice${data.due.count === 1 ? '' : 's'} waiting for payment.` : 'All invoices are paid.' }} What you use now goes on your next invoice.</p>
          </div>
          <div class="flex min-w-0 flex-[1_1_300px] flex-col gap-2">
            <template v-if="credit?.limit">
              <div class="flex justify-between gap-3 text-[13px]"><span>Credit used</span><span class="font-mono">{{ m(credit.used?.amount) }} of {{ m(credit.limit.amount) }}</span></div>
              <div class="h-2 rounded-full bg-white/15"><div class="h-2 rounded-full" :class="(creditUsed ?? 0) >= 90 ? 'bg-destructive' : (creditUsed ?? 0) >= 70 ? 'bg-warning' : 'bg-sidebar-primary'" :style="{ width: `${Math.min(100, creditUsed ?? 0)}%` }" /></div>
              <p class="text-[13px]">{{ m(credit.available?.amount) }} left before new orders wait for payment.</p>
            </template>
            <div class="mt-1 flex flex-wrap gap-2">
              <Button v-if="data.due.count" as-child variant="secondary"><RouterLink :to="{ name: 'invoices.index', query: { status: 'open' } }">Pay now</RouterLink></Button>
              <Button as-child variant="outline" class="border-white/30 bg-transparent text-white shadow-none hover:bg-white/10 hover:text-white"><RouterLink :to="{ name: 'invoices.index' }"><ReceiptText class="size-4" aria-hidden="true" />Invoices</RouterLink></Button>
            </div>
          </div>
        </template>
      </section>

      <!-- Four numbers. -->
      <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <section class="rounded-[22px] border bg-card p-5">
          <p class="text-[13px] text-muted-foreground">Since your last invoice</p>
          <p class="mt-1 font-mono text-2xl font-bold">{{ m(data.accruing?.estimated.amount ?? data.unbilled.amount) }}</p>
          <p class="mt-1 text-[13px] text-muted-foreground">{{ data.accruing ? `${m(data.accruing.charged.amount)} already paid from your wallet` : 'On your next invoice. Before tax.' }}</p>
        </section>
        <section class="rounded-[22px] border bg-card p-5">
          <p class="text-[13px] text-muted-foreground">This month so far</p>
          <p class="mt-1 font-mono text-2xl font-bold">{{ thisMonth ? m(thisMonth.total) : '—' }}</p>
          <p class="mt-1 text-[13px] text-muted-foreground">
            <template v-if="lastMonth">Last month {{ m(lastMonth.total) }}<template v-if="change !== null"> · <span :class="change > 0 ? 'text-warning-foreground' : 'text-success-foreground'">{{ change > 0 ? '+' : '' }}{{ change }}%</span></template></template>
            <template v-else>Before tax.</template>
          </p>
        </section>
        <section class="rounded-[22px] border bg-card p-5">
          <p class="text-[13px] text-muted-foreground">{{ data.running ? 'Running cost a day' : 'A day, on average' }}</p>
          <p class="mt-1 font-mono text-2xl font-bold">{{ perDay !== null ? m(amount(perDay)) : '—' }}</p>
          <p class="mt-1 text-[13px] text-muted-foreground">{{ data.running ? `Hourly resources, ${m(data.running.hourly.amount)} an hour` : 'This month so far, before tax.' }}</p>
        </section>
        <section class="rounded-[22px] border bg-card p-5">
          <div class="flex justify-between text-[13px] text-muted-foreground"><span>Monthly budget</span><span v-if="budgetShare !== null">{{ budgetShare }}%</span></div>
          <template v-if="budget?.amount">
            <p class="mt-1 font-mono text-2xl font-bold">{{ m(budget.spend.amount) }}</p>
            <p class="mt-1 text-[13px] text-muted-foreground">of {{ m(budget.amount.amount) }} this month</p>
            <div class="mt-2 h-1.5 rounded-full bg-muted"><div class="h-1.5 rounded-full" :class="(budgetShare ?? 0) >= 100 ? 'bg-destructive' : (budgetShare ?? 0) >= 80 ? 'bg-warning-foreground' : 'bg-primary'" :style="{ width: `${Math.min(100, budgetShare ?? 0)}%` }" /></div>
          </template>
          <template v-else>
            <p class="mt-1 text-2xl font-bold text-muted-foreground">No budget</p>
            <RouterLink :to="{ name: 'costs' }" class="mt-1 inline-block text-[13px] font-semibold text-primary hover:underline">Set one on Costs</RouterLink>
          </template>
        </section>
      </div>

      <div class="flex flex-wrap items-start gap-5">
        <div class="flex min-w-0 flex-[999_1_560px] flex-col gap-5">
          <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
            <SectionHeader title="Where it goes" hint="This month so far, before tax."><RouterLink :to="{ name: 'costs' }" class="text-[13px] font-semibold text-primary hover:underline">Costs</RouterLink></SectionHeader>
            <template v-if="split.length">
              <div class="flex h-3 gap-0.5 overflow-hidden rounded-full" role="img" :aria-label="split.map((k) => `${k.label} ${k.share}%`).join(', ')">
                <div v-for="k in split" :key="k.key" :style="{ width: `${k.share}%`, background: k.color }" />
              </div>
              <ul class="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
                <li v-for="k in split" :key="k.key" class="flex items-center gap-2"><span class="size-2.5 shrink-0 rounded-[3px]" :style="{ background: k.color }" aria-hidden="true" />{{ k.label }}<span class="ml-auto font-mono">{{ m(k.amount) }}</span></li>
              </ul>
            </template>
            <p v-else class="text-sm text-muted-foreground">Nothing charged this month yet.</p>
            <div v-if="top.length" class="flex flex-col gap-1.5 border-t pt-3">
              <p class="text-[13px] text-muted-foreground">Most since your last invoice</p>
              <div v-for="r in top" :key="`${r.kind}:${r.id}`" class="flex items-center gap-3 text-sm"><span class="w-16 shrink-0 text-[12px] text-muted-foreground capitalize">{{ r.kind }}</span><span class="min-w-0 flex-1 truncate font-mono">{{ r.name ?? r.id }}</span><span class="font-mono">{{ m(r.amount.amount) }}</span></div>
            </div>
          </section>

          <section class="flex flex-col gap-1 rounded-[22px] border bg-card p-6">
            <SectionHeader title="Coming up" hint="Renewals and instalments in the next 45 days, before tax."><RouterLink :to="{ name: 'subscriptions' }" class="text-[13px] font-semibold text-primary hover:underline">Subscriptions</RouterLink></SectionHeader>
            <ul v-if="coming.length" class="mt-2 divide-y">
              <li v-for="c in coming" :key="c.at + c.what" class="flex items-center gap-3 py-2.5 text-sm">
                <span class="w-14 shrink-0 text-[12.5px] text-muted-foreground">{{ dateText(c.at).replace(/ \d{4}$/, '') }}</span>
                <span class="min-w-0 flex-1"><span class="block truncate">{{ c.what }}</span><span class="block text-[12.5px] text-muted-foreground">{{ c.note }}</span></span>
                <span class="font-mono">{{ c.amount ? m(c.amount.amount) : '—' }}</span>
              </li>
            </ul>
            <p v-else class="mt-2 text-sm text-muted-foreground">Nothing renews in the next 45 days. Hourly resources are charged as they run.</p>
          </section>
        </div>

        <div class="flex min-w-0 flex-[1_1_340px] flex-col gap-5">
          <!-- Prepaid: the wallet's latest movements; pay later: the latest invoices. -->
          <section v-if="prepaid" class="flex flex-col gap-1 rounded-[22px] border bg-card p-6">
            <SectionHeader title="Wallet activity"><RouterLink :to="{ name: 'wallet-transactions.index' }" class="text-[13px] font-semibold text-primary hover:underline">Wallet</RouterLink></SectionHeader>
            <ul v-if="data.wallet_activity?.length" class="mt-2 divide-y">
              <li v-for="t in data.wallet_activity" :key="t.id" class="flex gap-3 py-2.5 text-sm">
                <span class="min-w-0 flex-1"><span class="block truncate">{{ walletTypeText[t.type] ?? t.type }}</span><span class="block text-[12.5px] text-muted-foreground">{{ dateTimeShort(t.occurred_at) }}</span></span>
                <span class="font-mono" :class="paise(t.amount.amount) > 0n ? 'text-success-foreground' : ''">{{ paise(t.amount.amount) > 0n ? '+' : '−' }}{{ m(amount(abs(paise(t.amount.amount)))) }}</span>
              </li>
            </ul>
            <p v-else class="mt-2 text-sm text-muted-foreground">No wallet movements yet.</p>
          </section>
          <section v-else class="flex flex-col gap-1 rounded-[22px] border bg-card p-6">
            <SectionHeader title="Latest invoices"><RouterLink :to="{ name: 'invoices.index' }" class="text-[13px] font-semibold text-primary hover:underline">All invoices</RouterLink></SectionHeader>
            <ul v-if="data.recent_invoices.length" class="mt-2 divide-y">
              <li v-for="i in data.recent_invoices.slice(0, 5)" :key="i.id" class="flex gap-3 py-2.5 text-sm">
                <RouterLink :to="{ name: 'invoices.show', params: { invoice: i.id } }" class="min-w-0 flex-1 hover:underline"><span class="block truncate font-mono">{{ i.number ?? 'Invoice' }}</span><span class="block text-[12.5px] text-muted-foreground">{{ dateText(i.issue_date) }} · {{ i.status === 'open' ? 'due' : i.status }}</span></RouterLink>
                <span class="font-mono">{{ m(i.total.amount) }}</span>
              </li>
            </ul>
            <p v-else class="mt-2 text-sm text-muted-foreground">No invoices yet: the first comes at the end of your billing period.</p>
          </section>

          <section class="flex flex-col gap-2 rounded-[22px] border bg-card p-6">
            <SectionHeader title="Discounts and credits"><RouterLink :to="{ name: 'offers' }" class="text-[13px] font-semibold text-primary hover:underline">{{ activeOffers.length || liveCredits.length ? 'Manage' : 'Redeem a coupon' }}</RouterLink></SectionHeader>
            <p v-for="d in activeOffers.slice(0, 3)" :key="d.id" class="text-sm"><span class="font-semibold">{{ d.discount?.name ?? 'Discount' }}</span><br><span class="text-[13px] text-muted-foreground">{{ d.periods_remaining !== null ? `${d.periods_remaining} invoice${d.periods_remaining === 1 ? '' : 's'} left` : d.discount?.duration === 'forever' ? 'On every invoice' : 'On your next invoice' }}<template v-if="d.coupon_code"> · code <span class="font-mono">{{ d.coupon_code }}</span></template></span></p>
            <p v-for="c in liveCredits.slice(0, 2)" :key="c.id" class="text-sm"><span class="font-semibold">{{ c.reason }}</span><br><span class="text-[13px] text-muted-foreground">{{ formatMoney(c.remaining, c.currency) }} of promotional credit left</span></p>
            <p v-if="!activeOffers.length && !liveCredits.length" class="text-sm text-muted-foreground">None right now.</p>
          </section>

          <section class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 rounded-[22px] border bg-card p-6 text-sm">
            <h2 class="col-span-2 mb-1 text-[17px] font-bold">Account</h2>
            <span class="text-muted-foreground">Status</span>
            <span class="text-right font-semibold" :class="!accountStatus || accountStatus.state === 'active' ? 'text-success-foreground' : accountStatus.state === 'at_risk' ? 'text-warning-foreground' : 'text-destructive'">
              {{ statusText[accountStatus?.state ?? 'active'] }}<span v-if="accountStatus && accountStatus.state !== 'active'" class="block text-[12.5px] font-normal text-muted-foreground">{{ accountStatusCause(accountStatus.reason).text }}</span>
            </span>
            <span class="text-muted-foreground">Billing</span><span class="text-right">{{ prepaid ? 'Prepaid wallet' : 'Pay later (invoice)' }} · {{ currency }}</span>
            <template v-if="prepaid">
              <span class="text-muted-foreground">To pay</span><span class="text-right font-semibold" :class="data.due.count ? 'text-warning-foreground' : 'text-success-foreground'">{{ data.due.count ? m(data.due.amount.amount) : 'Nothing due' }}</span>
              <span class="text-muted-foreground">Low-balance alert</span><span class="text-right">{{ wallet?.low_balance_threshold ? `below ${m(wallet.low_balance_threshold.amount)}` : '—' }}</span>
            </template>
            <template v-else-if="credit?.limit">
              <span class="text-muted-foreground">Credit limit</span><span class="text-right font-mono">{{ m(credit.limit.amount) }}</span>
            </template>
            <span class="text-muted-foreground">Details</span><RouterLink :to="{ name: 'billing-profile' }" class="text-right font-semibold text-primary hover:underline">Billing profile</RouterLink>
          </section>
        </div>
      </div>
    </template>
  </div>
</template>
