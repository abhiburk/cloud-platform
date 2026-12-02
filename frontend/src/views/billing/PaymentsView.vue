<script setup lang="ts">
import { dateTimeText } from '@/lib/dates'
import PageHeader from '@/components/layout/PageHeader.vue'
import SearchBox from '@/components/compute/SearchBox.vue'
import { useInfiniteQuery } from '@tanstack/vue-query'
import { refDebounced } from '@vueuse/core'
import { computed, ref } from 'vue'
import { RouterLink } from 'vue-router'

import StatusBadge from '@/components/compute/StatusBadge.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { billingApi, methodText } from '@/lib/billing'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/** Every payment, newest first: method, what it paid (an invoice, or the wallet), refunds. Receipts come by email from CloudBill. */
const auth = useAuth()
const org = computed(() => auth.organization!.id)
// Searched by CloudBill (part of the reference, or the exact amount), once typing pauses.
const search = ref('')
const query = refDebounced(computed(() => search.value.trim()), 300)
const { data, error, fetchNextPage, hasNextPage, isFetchingNextPage } = useInfiniteQuery({
  queryKey: computed(() => ['payments', org.value, query.value]),
  queryFn: ({ pageParam }) => billingApi.payments(org.value, pageParam, query.value),
  initialPageParam: null as string | null,
  getNextPageParam: (last) => last.next_cursor,
  enabled: computed(() => auth.can('billing.view')),
})
const payments = computed(() => data.value?.pages.flatMap((p) => p.data) ?? [])
const money = (m: { amount: string; currency: string }) => formatMoney(m.amount, m.currency)
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Payments">
      <template #description>Money you paid us, newest first. A receipt is emailed for each one.</template>
    </PageHeader>
    <Alert v-if="!auth.can('billing.view')"><AlertDescription>Your role doesn't include billing. Ask an owner or admin.</AlertDescription></Alert>
    <SearchBox v-else v-model="search" label="Search payments" placeholder="Reference or amount" class="md:ml-auto" />
    <Alert v-if="auth.can('billing.view') && error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!data" class="h-64 rounded-[22px]" />
    <section v-else-if="!payments.length" class="rounded-[22px] border bg-card p-10 text-center text-muted-foreground">{{ query ? 'Nothing matches your search.' : 'No payments yet.' }}</section>
    <section v-else class="rounded-[22px] border bg-card">
      <div class="overflow-x-auto">
        <table class="w-full min-w-[760px] text-sm">
          <thead class="border-b bg-muted/50 text-left text-[13px] text-muted-foreground">
            <tr><th class="px-5 py-3 font-medium">Date</th><th class="px-3 py-3 font-medium">For</th><th class="px-3 py-3 font-medium">Method</th><th class="px-3 py-3 font-medium">Status</th><th class="px-5 py-3 text-right font-medium">Amount</th></tr>
          </thead>
          <tbody class="divide-y">
            <tr v-for="p in payments" :key="p.id">
              <td class="px-5 py-3 whitespace-nowrap">{{ dateTimeText(p.paid_at) }}<p v-if="p.reference" class="font-mono text-[12px] text-muted-foreground">{{ p.reference }}</p></td>
              <td class="px-3 py-3">
                <template v-for="(a, n) in p.applied_to" :key="n">
                  <p v-if="a.kind === 'invoice' && a.invoice_id"><RouterLink :to="{ name: 'invoices.show', params: { invoice: a.invoice_id } }" class="font-mono text-primary hover:underline">{{ a.invoice_number ?? 'Invoice' }}</RouterLink>
                    <span v-if="p.applied_to.length > 1" class="ml-1 font-mono text-[12px] text-muted-foreground">{{ money(a.amount) }}</span></p>
                  <p v-else-if="a.kind === 'wallet'">Wallet top-up</p>
                  <p v-else>Debit note</p>
                </template>
                <p v-if="!p.applied_to.length" class="text-muted-foreground">{{ p.purpose === 'wallet_top_up' ? 'Wallet top-up' : '—' }}</p>
                <p v-if="p.failure" class="text-[12px] text-destructive">{{ p.failure }}</p>
              </td>
              <td class="px-3 py-3">{{ methodText[p.method ?? ''] ?? p.method ?? '—' }}</td>
              <td class="px-3 py-3"><StatusBadge :status="p.status" /></td>
              <td class="px-5 py-3 text-right font-mono font-semibold">{{ money(p.amount) }}
                <p v-if="Number(p.refunded.amount) > 0" class="text-[12px] font-normal text-muted-foreground">{{ money(p.refunded) }} refunded</p></td>
            </tr>
          </tbody>
        </table>
      </div>
      <div v-if="hasNextPage" class="border-t p-4 text-center"><Button variant="outline" :disabled="isFetchingNextPage" @click="fetchNextPage()">{{ isFetchingNextPage ? 'Loading…' : 'Show older payments' }}</Button></div>
    </section>
  </div>
</template>
