<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { AlertTriangle, CheckCircle2, Loader2, ReceiptText, Wallet } from 'lucide-vue-next'
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'

import TopUpForm from '@/components/billing/TopUpForm.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { billingApi, useBalance } from '@/lib/billing'
import { dateTimeShort } from '@/lib/dates'
import { daysAt } from '@/lib/money'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/**
 * Wallet top-ups after onboarding. Back from CloudBill's payment page (?returned=top-up), the page waits until
 * CloudBill's balance differs from the one before paying (remembered for this tab only); the return itself proves
 * nothing. After 20 seconds the customer chooses to try again or keep waiting, as during onboarding.
 */
const auth = useAuth()
const route = useRoute()
const router = useRouter()
const queries = useQueryClient()
const org = computed(() => auth.organization?.id)
const storageKey = computed(() => `top-up-before:${org.value}`)

const returned = ref(route.query.returned === 'top-up' ? sessionStorage.getItem(storageKey.value) : null)
const phase = ref<'form' | 'confirming' | 'not_confirmed' | 'received'>(returned.value !== null ? 'confirming' : 'form')
const { data: balance, error, refetch } = useBalance(org, computed(() => auth.can('billing.view')))
// The running cost a day (the billing overview's), for how long the balance and each top-up last; the latest top-ups.
const prepaid = computed(() => balance.value?.payment_model === 'prepaid')
const { data: overview } = useQuery({ queryKey: computed(() => ['billing-overview', org.value]), queryFn: () => billingApi.overview(org.value!), enabled: computed(() => !!org.value && prepaid.value) })
const daily = computed(() => overview.value?.running?.daily.amount ?? null)
const days = computed(() => (balance.value?.wallet ? daysAt(balance.value.wallet.available.amount, daily.value) : null))
const { data: recent } = useQuery({ queryKey: computed(() => ['payments', org.value, 'top-ups']), queryFn: () => billingApi.payments(org.value!, null, '', 'succeeded'), enabled: computed(() => !!org.value && prepaid.value) })
const topUps = computed(() => (recent.value?.data ?? []).filter((p) => p.purpose === 'wallet_top_up' || p.applied_to.some((x) => x.kind === 'wallet')).slice(0, 3))
const m = (v: string | null | undefined) => formatMoney(v ?? '0', balance.value?.currency ?? 'INR')

let poll: ReturnType<typeof setInterval> | undefined
let giveUp: ReturnType<typeof setTimeout> | undefined
function wait(): void {
  phase.value = 'confirming'
  clearInterval(poll)
  clearTimeout(giveUp)
  poll = setInterval(() => refetch(), 3000)
  giveUp = setTimeout(() => { phase.value = 'not_confirmed' }, 20_000)
}
function stop(): void {
  clearInterval(poll)
  clearTimeout(giveUp)
}
if (phase.value === 'confirming') wait()
onBeforeUnmount(stop)
watch(balance, (b) => {
  if (returned.value !== null && b?.wallet && b.wallet.available.amount !== returned.value) {
    stop()
    sessionStorage.removeItem(storageKey.value)
    returned.value = null
    phase.value = 'received'
    router.replace({ query: {} })
  }
})

function paying(): void {
  if (balance.value?.wallet) sessionStorage.setItem(storageKey.value, balance.value.wallet.available.amount)
}
function again(): void {
  stop()
  sessionStorage.removeItem(storageKey.value)
  returned.value = null
  phase.value = 'form'
  router.replace({ query: {} })
  queries.invalidateQueries({ queryKey: ['billing-balance', org.value] })
}
</script>

<template>
  <div class="mx-auto flex w-full max-w-6xl flex-col gap-5">
    <Alert v-if="!auth.can('billing.view')"><AlertDescription>Your role in this organization doesn't include billing. Ask the owner or a billing member to add funds.</AlertDescription></Alert>
    <Alert v-else-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <div v-else-if="!balance" class="flex flex-col gap-4" aria-busy="true"><Skeleton class="h-24 w-full" /><Skeleton class="h-64 w-full" /></div>

    <div v-else-if="balance.payment_model === 'postpaid'" class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
      <h1 class="text-2xl font-bold">Your account pays later by invoice</h1>
      <p class="text-muted-foreground">There's no wallet to top up: you get an invoice for what you use, paid with your saved card or by transfer.</p>
      <div class="flex flex-wrap gap-2">
        <Button as-child><RouterLink :to="{ name: 'invoices.index' }"><ReceiptText class="size-4" aria-hidden="true" />Invoices</RouterLink></Button>
        <Button as-child variant="outline" class="bg-card shadow-none"><RouterLink :to="{ name: 'payment-methods.index' }">Payment methods</RouterLink></Button>
      </div>
    </div>

    <template v-else-if="balance.wallet">
      <!-- The wallet, as on the Billing overview: how long it lasts at the running cost. -->
      <section class="flex flex-wrap items-center gap-6 rounded-[22px] bg-sidebar p-6 text-sidebar-foreground sm:p-7">
        <div class="min-w-0 flex-[1_1_260px]">
          <p class="text-[13px]">Wallet balance</p>
          <p class="mt-1 font-mono text-4xl font-bold text-white">{{ m(balance.wallet.available.amount) }}</p>
          <p class="mt-2 text-sm">
            <template v-if="days !== null && daily">About <strong class="text-white">{{ days }} day{{ days === 1 ? '' : 's' }}</strong> at {{ m(daily) }} a day for what runs hourly.</template>
            <template v-else>Nothing runs hourly right now.</template>
            <template v-if="balance.wallet.minimum_balance"> New machines stop below {{ m(balance.wallet.minimum_balance.amount) }}.</template>
          </p>
        </div>
        <div v-if="days !== null" class="flex min-w-0 flex-[1_1_260px] flex-col gap-2">
          <div class="flex justify-between text-[13px]"><span>Days left</span><span class="font-mono">{{ days }}</span></div>
          <div class="h-2 rounded-full bg-white/15"><div class="h-2 rounded-full" :class="days < 7 ? 'bg-destructive' : days < 15 ? 'bg-warning' : 'bg-sidebar-primary'" :style="{ width: `${Math.min(100, (days / 30) * 100)}%` }" /></div>
          <p v-if="balance.wallet.reserved.amount !== '0.00'" class="text-[13px]">{{ m(balance.wallet.reserved.amount) }} reserved for running services.</p>
        </div>
      </section>

      <div class="flex flex-wrap items-start gap-5">
      <div class="min-w-0 flex-[999_1_520px] rounded-[22px] border bg-card p-5 sm:p-8">
        <div v-if="phase === 'confirming'" class="flex flex-col items-start gap-4">
          <Loader2 class="size-12 animate-spin text-primary" aria-hidden="true" />
          <h1 class="text-2xl font-bold" aria-live="polite">Confirming your payment…</h1>
          <p class="max-w-lg text-muted-foreground">We're waiting for the confirmation. This usually takes a few seconds.</p>
        </div>
        <div v-else-if="phase === 'not_confirmed'" class="flex flex-col items-start gap-4">
          <span class="flex size-13 items-center justify-center rounded-2xl bg-warning text-warning-foreground"><AlertTriangle class="size-6" aria-hidden="true" /></span>
          <h1 class="text-2xl font-bold" aria-live="polite">Your payment isn't confirmed yet</h1>
          <p class="max-w-lg text-muted-foreground">
            If the payment failed or you closed the page, try again.
            <strong class="font-semibold text-foreground">If money has already left your account, don't pay again:</strong> it's added here as soon as your bank confirms it.
          </p>
          <div class="flex flex-wrap gap-3">
            <Button class="h-11" @click="again">Try again</Button>
            <Button variant="outline" class="h-11" @click="wait">Keep waiting</Button>
          </div>
        </div>
        <div v-else-if="phase === 'received'" class="flex flex-col items-start gap-4">
          <span class="flex size-13 items-center justify-center rounded-2xl bg-success text-success-foreground"><CheckCircle2 class="size-7" aria-hidden="true" /></span>
          <h1 class="text-2xl font-bold" aria-live="polite">Payment received</h1>
          <p class="max-w-lg text-muted-foreground">Your wallet balance is now {{ formatMoney(balance.wallet.available.amount, balance.currency) }}. The tax invoice is on its way to your billing email.</p>
          <div class="flex flex-wrap gap-3">
            <Button as-child class="h-11"><RouterLink to="/">Go to dashboard</RouterLink></Button>
            <Button variant="outline" class="h-11" @click="phase = 'form'">Add more</Button>
          </div>
        </div>
        <TopUpForm
          v-else
          :org="org!"
          :currency="balance.currency"
          :minimum="balance.wallet.minimum_top_up.amount"
          :can-pay="auth.can('billing.manage')"
          title="Add funds"
          :intro="`Hourly charges come out of your wallet. Smallest top-up: ${formatMoney(balance.wallet.minimum_top_up.amount, balance.currency)}.`"
          :daily="daily"
          @paying="paying"
        />
      </div>
      <aside class="flex min-w-0 flex-[1_1_300px] flex-col gap-5">
        <section class="flex flex-col gap-2 rounded-[22px] border bg-card p-6 text-sm">
          <h2 class="text-[17px] font-bold">How top-ups work</h2>
          <p class="text-muted-foreground">You pay the amount plus GST on a secure page (UPI, card or net banking). The full amount goes into your wallet, and a tax invoice for the GST comes by email.</p>
          <p class="text-muted-foreground">Usage is then paid from the wallet without more tax.</p>
        </section>
        <section class="flex flex-col gap-1 rounded-[22px] border bg-card p-6 text-sm">
          <h2 class="mb-1 text-[17px] font-bold">Recent top-ups</h2>
          <div v-for="p in topUps" :key="p.id" class="flex justify-between gap-3 border-b py-2 last:border-b-0"><span class="text-muted-foreground">{{ dateTimeShort(p.paid_at) }}</span><span class="font-mono">{{ formatMoney(p.amount.amount, p.amount.currency) }}</span></div>
          <p v-if="!topUps.length" class="text-muted-foreground">None yet.</p>
          <RouterLink :to="{ name: 'payments.index' }" class="mt-1 text-[13px] font-semibold text-primary hover:underline">All payments</RouterLink>
        </section>
        <section class="flex flex-col gap-1 rounded-[22px] border bg-card p-6 text-sm">
          <h2 class="text-[17px] font-bold">Low-balance alert</h2>
          <p class="text-muted-foreground">{{ balance.wallet.low_balance_threshold ? `We email you below ${m(balance.wallet.low_balance_threshold.amount)}.` : 'No alert set.' }} <RouterLink :to="{ name: 'wallet-transactions.index' }" class="font-semibold text-primary hover:underline"><Wallet class="mr-0.5 inline size-3.5" aria-hidden="true" />Change</RouterLink></p>
        </section>
      </aside>
      </div>
    </template>
  </div>
</template>
