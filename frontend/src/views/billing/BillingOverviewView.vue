<script setup lang="ts">
import PageHeader from '@/components/layout/PageHeader.vue'
import { useQuery } from '@tanstack/vue-query'
import { ReceiptText } from 'lucide-vue-next'
import { computed } from 'vue'
import { RouterLink } from 'vue-router'

import BalanceCard from '@/components/billing/BalanceCard.vue'
import InvoiceTable from '@/components/billing/InvoiceTable.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { billingApi } from '@/lib/billing'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/** Billing overview (design: Workspace — Billing): balance, charges since the last invoice, what is due, latest invoices. */
const auth = useAuth()
const org = computed(() => auth.organization!.id)
const { data, error } = useQuery({ queryKey: computed(() => ['billing-overview', org.value]), queryFn: () => billingApi.overview(org.value), enabled: computed(() => auth.can('billing.view')) })
const prepaid = computed(() => data.value?.balance.payment_model === 'prepaid')
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Billing">
      <template #description>{{ prepaid ? 'Prepaid: charges come out of your wallet as you go.' : data ? 'Pay later: you get an invoice for what you used.' : 'Your balance, charges and invoices.' }}</template>
    </PageHeader>
    <Alert v-if="!auth.can('billing.view')"><AlertDescription>Your role doesn't include billing. Ask an owner or admin.</AlertDescription></Alert>
    <Alert v-else-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <template v-else-if="!data"><Skeleton class="h-28 rounded-[22px]" /><div class="grid gap-4 md:grid-cols-2"><Skeleton class="h-40 rounded-[22px]" /><Skeleton class="h-40 rounded-[22px]" /></div></template>

    <template v-else>
      <BalanceCard />
      <div class="grid gap-4 md:grid-cols-2">
        <section v-if="!data.accruing" class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Since your last invoice" hint="Charges so far, before tax. They go on your next invoice." />
          <p class="font-mono text-3xl font-bold">{{ formatMoney(data.unbilled.amount, data.unbilled.currency) }}</p>
          <p class="text-[13px] text-muted-foreground">An estimate, updated hourly. The invoice is the final amount.</p>
        </section>
        <section v-if="data.accruing" class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Since your last invoice" hint="Charges so far, before tax. They go on your next invoice." />
          <p class="font-mono text-3xl font-bold">{{ formatMoney(data.accruing.estimated.amount, data.accruing.estimated.currency) }}</p>
          <p class="text-[13px] text-muted-foreground"><span class="font-mono text-foreground">{{ formatMoney(data.accruing.charged.amount, data.accruing.charged.currency) }}</span> of it already paid from your wallet.</p>
        </section>
        <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
          <SectionHeader title="To pay" hint="Invoices waiting for payment.">
            <span class="rounded-full px-3 py-1.5 text-[13px] font-semibold" :class="data.due.count ? 'bg-warning text-warning-foreground' : 'bg-secondary text-secondary-foreground'">{{ data.due.count ? `${data.due.count} due` : '✓ nothing due' }}</span>
          </SectionHeader>
          <p class="font-mono text-3xl font-bold">{{ formatMoney(data.due.amount.amount, data.due.amount.currency) }}</p>
          <Button v-if="data.due.count" as-child variant="outline" class="w-fit"><RouterLink :to="{ name: 'invoices.index', query: { status: 'open' } }">See what's due</RouterLink></Button>
          <p v-else class="text-[13px] text-muted-foreground">All invoices are paid.</p>
        </section>
      </div>

      <section class="flex flex-col gap-2 rounded-[22px] border bg-card">
        <div class="px-6 pt-6"><SectionHeader title="Invoices and receipts" hint="Tax invoices for what you used. Download any as PDF.">
          <RouterLink :to="{ name: 'invoices.index' }" class="text-[13px] font-semibold text-primary hover:underline">All invoices</RouterLink>
        </SectionHeader></div>
        <InvoiceTable v-if="data.recent_invoices.length" :org="org" :invoices="data.recent_invoices" />
        <div v-else class="flex flex-col items-center gap-2 px-6 pt-4 pb-8 text-center">
          <span class="flex size-11 items-center justify-center rounded-2xl bg-secondary text-primary"><ReceiptText class="size-5" aria-hidden="true" /></span>
          <p class="font-semibold">No invoices yet</p>
          <p class="max-w-md text-sm text-muted-foreground">Your first invoice arrives at the end of your billing period.</p>
        </div>
      </section>
    </template>
  </div>
</template>
