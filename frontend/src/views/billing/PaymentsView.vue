<script setup lang="ts">
import { useInfiniteQuery, useQuery } from '@tanstack/vue-query'
import { refDebounced } from '@vueuse/core'
import { Download } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { RouterLink } from 'vue-router'

import FilterTabs from '@/components/compute/FilterTabs.vue'
import SearchBox from '@/components/compute/SearchBox.vue'
import StatusBadge from '@/components/compute/StatusBadge.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { billingApi, methodText, type Payment } from '@/lib/billing'
import { dateTimeShort, dateTimeText } from '@/lib/dates'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/**
 * Every payment, newest first: totals on top (paid this month, the last payment, failures in 30 days, refunds), then by
 * status, searched by reference or exact amount. What each paid (an invoice, or the wallet) and what to do next: see
 * the invoice, try a failed top-up again, pay a failed invoice now. Receipts come by email from CloudBill.
 */
const auth = useAuth()
const org = computed(() => auth.organization!.id)
const allowed = computed(() => auth.can('billing.view'))
const { data: summary } = useQuery({ queryKey: computed(() => ['payments-summary', org.value]), queryFn: () => billingApi.paymentsSummary(org.value), enabled: allowed })
const filter = ref<'all' | 'succeeded' | 'open' | 'failed' | 'refunded'>('all')
const tabs = [
  { value: 'all' as const, label: 'All' }, { value: 'succeeded' as const, label: 'Succeeded' }, { value: 'open' as const, label: 'Not completed' },
  { value: 'failed' as const, label: 'Failed' }, { value: 'refunded' as const, label: 'Refunded' },
]
// Searched by CloudBill (part of the reference, or the exact amount), once typing pauses.
const search = ref('')
const query = refDebounced(computed(() => search.value.trim()), 300)
const { data, error, fetchNextPage, hasNextPage, isFetchingNextPage } = useInfiniteQuery({
  queryKey: computed(() => ['payments', org.value, query.value, filter.value]),
  queryFn: ({ pageParam }) => billingApi.payments(org.value, pageParam, query.value, filter.value === 'all' ? '' : filter.value),
  initialPageParam: null as string | null,
  getNextPageParam: (last) => last.next_cursor,
  enabled: allowed,
})
const payments = computed(() => data.value?.pages.flatMap((p) => p.data) ?? [])
const money = (m: { amount: string; currency: string }) => formatMoney(m.amount, m.currency)
const topUp = (p: Payment) => p.purpose === 'wallet_top_up' || p.applied_to.some((a) => a.kind === 'wallet')
const invoiceOf = (p: Payment) => p.applied_to.find((a) => a.kind === 'invoice' && a.invoice_id)?.invoice_id ?? null
const failed = (p: Payment) => ['failed', 'cancelled'].includes(p.status)
const when = (p: Payment) => p.paid_at ?? p.created_at ?? null

// The rows shown, as a CSV for the customer's books (CloudBill's figures as they are).
function csv(): void {
  const rows = [['When', 'Reference', 'For', 'Method', 'Status', 'Amount', 'Refunded', 'Currency'], ...payments.value.map((p) => [
    when(p) ?? '', p.reference ?? '', p.applied_to.map((a) => (a.kind === 'invoice' ? (a.invoice_number ?? 'Invoice') : a.kind === 'wallet' ? 'Wallet top-up' : 'Debit note')).join('; ') || (topUp(p) ? 'Wallet top-up' : ''),
    methodText[p.method ?? ''] ?? p.method ?? '', p.status, p.amount.amount, p.refunded.amount, p.amount.currency,
  ])]
  const blob = new Blob([rows.map((r) => r.map((c) => `"${String(c).replaceAll('"', '""')}"`).join(',')).join('\n')], { type: 'text/csv' })
  const link = document.createElement('a')
  link.href = URL.createObjectURL(blob)
  link.download = 'payments.csv'
  link.click()
  URL.revokeObjectURL(link.href)
}
</script>

<template>
  <div class="flex flex-col gap-5">
    <PageHeader title="Payments">
      <template #description>Money you paid us, newest first. A receipt is emailed for each one.</template>
      <template v-if="payments.length" #actions><Button variant="outline" class="bg-card shadow-none" @click="csv"><Download class="size-4" aria-hidden="true" />CSV</Button></template>
    </PageHeader>
    <Alert v-if="!allowed"><AlertDescription>Your role doesn't include billing. Ask an owner or admin.</AlertDescription></Alert>
    <template v-else>
      <div class="grid grid-cols-2 gap-3 xl:grid-cols-4">
        <section class="rounded-[20px] border bg-card p-4 sm:p-5">
          <p class="text-[13px] text-muted-foreground">Paid this month</p>
          <p class="mt-1 font-mono text-xl font-bold sm:text-2xl">{{ summary ? money(summary.paid_this_month) : '—' }}</p>
          <p class="text-[12.5px] text-muted-foreground">{{ summary ? `${summary.paid_this_month_count} payment${summary.paid_this_month_count === 1 ? '' : 's'}` : '' }}</p>
        </section>
        <section class="rounded-[20px] border bg-card p-4 sm:p-5">
          <p class="text-[13px] text-muted-foreground">Last payment</p>
          <p class="mt-1 font-mono text-xl font-bold sm:text-2xl">{{ summary?.last ? money(summary.last.amount) : '—' }}</p>
          <p class="text-[12.5px] text-muted-foreground">{{ summary?.last ? `${dateTimeShort(summary.last.paid_at)} · ${methodText[summary.last.method ?? ''] ?? summary.last.method ?? ''}` : 'None yet' }}</p>
        </section>
        <button type="button" class="rounded-[20px] border bg-card p-4 text-left hover:border-primary/40 sm:p-5" @click="filter = 'failed'">
          <p class="text-[13px] text-muted-foreground">Failed, last 30 days</p>
          <p class="mt-1 font-mono text-xl font-bold sm:text-2xl" :class="summary?.failed_30_days ? 'text-destructive' : ''">{{ summary?.failed_30_days ?? '—' }}</p>
          <p class="text-[12.5px] text-muted-foreground">{{ summary?.failed_30_days ? 'See which' : 'None' }}</p>
        </button>
        <section class="rounded-[20px] border bg-card p-4 sm:p-5">
          <p class="text-[13px] text-muted-foreground">Refunded</p>
          <p class="mt-1 font-mono text-xl font-bold sm:text-2xl">{{ summary ? money(summary.refunded) : '—' }}</p>
          <p class="text-[12.5px] text-muted-foreground">Back to where you paid from</p>
        </section>
      </div>

      <div class="flex flex-wrap items-center gap-3">
        <FilterTabs v-model="filter" :options="tabs" label="Filter payments" class="min-w-0 flex-[1_1_100%] md:flex-1" />
        <SearchBox v-model="search" label="Search payments" placeholder="Reference or amount" class="min-w-0 flex-1 md:flex-none" />
      </div>
      <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
      <Skeleton v-else-if="!data" class="h-64 rounded-[22px]" />
      <section v-else-if="!payments.length" class="rounded-[22px] border bg-card p-10 text-center text-muted-foreground">{{ query || filter !== 'all' ? 'Nothing matches.' : 'No payments yet.' }}</section>
      <section v-else class="overflow-hidden rounded-[22px] border bg-card">
        <!-- Desktop: a table; phones: each payment as a block. -->
        <table class="hidden w-full text-sm md:table">
          <thead class="border-b bg-muted/50 text-left text-[13px] text-muted-foreground">
            <tr><th class="px-5 py-3 font-medium">When</th><th class="px-3 py-3 font-medium">For</th><th class="px-3 py-3 font-medium">Method</th><th class="px-3 py-3 font-medium">Status</th><th class="px-3 py-3 text-right font-medium">Amount</th><th class="px-5 py-3"><span class="sr-only">Actions</span></th></tr>
          </thead>
          <tbody class="divide-y">
            <tr v-for="p in payments" :key="p.id">
              <td class="px-5 py-3 whitespace-nowrap">{{ dateTimeText(when(p)) }}<p v-if="p.reference" class="font-mono text-[12px] text-muted-foreground">{{ p.reference }}</p></td>
              <td class="px-3 py-3">
                <template v-for="(a, n) in p.applied_to" :key="n">
                  <p v-if="a.kind === 'invoice' && a.invoice_id"><RouterLink :to="{ name: 'invoices.show', params: { invoice: a.invoice_id } }" class="font-mono text-primary hover:underline">{{ a.invoice_number ?? 'Invoice' }}</RouterLink>
                    <span v-if="p.applied_to.length > 1" class="ml-1 font-mono text-[12px] text-muted-foreground">{{ money(a.amount) }}</span></p>
                  <p v-else-if="a.kind === 'wallet'">Wallet top-up</p>
                  <p v-else>Debit note</p>
                </template>
                <p v-if="!p.applied_to.length" class="text-muted-foreground">{{ topUp(p) ? 'Wallet top-up' : '—' }}</p>
                <p v-if="p.failure" class="text-[12px] text-destructive">{{ p.failure }}</p>
              </td>
              <td class="px-3 py-3">{{ methodText[p.method ?? ''] ?? p.method ?? '—' }}</td>
              <td class="px-3 py-3"><StatusBadge :status="p.status" /></td>
              <td class="px-3 py-3 text-right font-mono font-semibold">{{ money(p.amount) }}<p v-if="Number(p.refunded.amount) > 0" class="text-[12px] font-normal text-muted-foreground">{{ money(p.refunded) }} refunded</p></td>
              <td class="px-5 py-3 text-right whitespace-nowrap">
                <RouterLink v-if="(failed(p) || p.status === 'requires_action') && topUp(p) && auth.can('billing.manage')" :to="{ name: 'add-funds' }" class="text-[13px] font-semibold text-primary hover:underline">Try again</RouterLink>
                <RouterLink v-else-if="failed(p) && invoiceOf(p)" :to="{ name: 'invoices.show', params: { invoice: invoiceOf(p)! } }" class="text-[13px] font-semibold text-primary hover:underline">Pay now</RouterLink>
                <RouterLink v-else-if="invoiceOf(p)" :to="{ name: 'invoices.show', params: { invoice: invoiceOf(p)! } }" class="text-[13px] font-semibold text-primary hover:underline">Invoice</RouterLink>
              </td>
            </tr>
          </tbody>
        </table>
        <ul class="divide-y md:hidden">
          <li v-for="p in payments" :key="p.id" class="flex flex-col gap-1.5 px-4 py-3.5 text-sm">
            <div class="flex items-start gap-2">
              <span class="min-w-0 flex-1"><span class="block font-mono font-semibold">{{ money(p.amount) }}</span><span class="block text-[12.5px] text-muted-foreground">{{ dateTimeShort(when(p)) }} · {{ methodText[p.method ?? ''] ?? p.method ?? '—' }}</span></span>
              <StatusBadge :status="p.status" />
            </div>
            <p class="text-[13px]">{{ p.applied_to.find((a) => a.kind === 'invoice')?.invoice_number ?? (topUp(p) ? 'Wallet top-up' : '—') }}<span v-if="p.failure" class="block text-[12px] text-destructive">{{ p.failure }}</span></p>
            <RouterLink v-if="(failed(p) || p.status === 'requires_action') && topUp(p) && auth.can('billing.manage')" :to="{ name: 'add-funds' }" class="text-[13px] font-semibold text-primary">Try again</RouterLink>
            <RouterLink v-else-if="invoiceOf(p)" :to="{ name: 'invoices.show', params: { invoice: invoiceOf(p)! } }" class="text-[13px] font-semibold text-primary">{{ failed(p) ? 'Pay now' : 'Invoice' }}</RouterLink>
          </li>
        </ul>
        <div v-if="hasNextPage" class="border-t p-4 text-center"><Button variant="outline" :disabled="isFetchingNextPage" @click="fetchNextPage()">{{ isFetchingNextPage ? 'Loading…' : 'Show older payments' }}</Button></div>
      </section>
    </template>
  </div>
</template>
