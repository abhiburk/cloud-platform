<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { AlertTriangle, CheckCircle2, Loader2 } from 'lucide-vue-next'
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'

import TopUpForm from '@/components/billing/TopUpForm.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { levelClass, useBalance } from '@/lib/billing'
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
  <div class="mx-auto flex w-full max-w-3xl flex-col gap-5">
    <Alert v-if="!auth.can('billing.view')"><AlertDescription>Your role in this organization doesn't include billing. Ask the owner or a billing member to add funds.</AlertDescription></Alert>
    <Alert v-else-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <div v-else-if="!balance" class="flex flex-col gap-4" aria-busy="true"><Skeleton class="h-24 w-full" /><Skeleton class="h-64 w-full" /></div>

    <div v-else-if="balance.payment_model === 'postpaid'" class="flex flex-col gap-2 rounded-3xl border bg-card p-6">
      <h1 class="text-2xl font-bold">Your account pays later by invoice</h1>
      <p class="text-muted-foreground">There's no wallet to top up: each invoice is charged to your saved card.</p>
    </div>

    <template v-else-if="balance.wallet">
      <section class="flex flex-wrap items-end gap-x-8 gap-y-2 rounded-3xl border bg-card p-6">
        <div>
          <p class="text-[13px] text-muted-foreground">Wallet balance</p>
          <p class="font-mono text-3xl font-bold" :class="levelClass(balance.level)">{{ formatMoney(balance.wallet.available.amount, balance.currency) }}</p>
        </div>
        <p v-if="balance.wallet.reserved.amount !== '0.00'" class="text-[13px] text-muted-foreground">{{ formatMoney(balance.wallet.reserved.amount, balance.currency) }} reserved for running services</p>
        <p v-if="balance.level !== 'ok' && balance.wallet.minimum_balance" class="text-[13px]" :class="levelClass(balance.level)">
          {{ balance.level === 'critical' ? 'New machines stay blocked' : 'Top up soon: new machines are blocked' }} below {{ formatMoney(balance.wallet.minimum_balance.amount, balance.currency) }}.
        </p>
      </section>

      <div class="rounded-3xl border bg-card p-5 sm:p-8">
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
          :intro="`Machines are charged hourly from your wallet. Smallest top-up: ${formatMoney(balance.wallet.minimum_top_up.amount, balance.currency)}.`"
          @paying="paying"
        />
      </div>
    </template>
  </div>
</template>
