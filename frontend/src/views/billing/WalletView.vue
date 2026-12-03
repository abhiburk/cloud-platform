<script setup lang="ts">
import PageHeader from '@/components/layout/PageHeader.vue'
import { dateTimeText } from '@/lib/dates'
import { useInfiniteQuery, useQuery } from '@tanstack/vue-query'
import { ChevronDown } from 'lucide-vue-next'
import { computed, ref } from 'vue'

import BalanceCard from '@/components/billing/BalanceCard.vue'
import ChargeBreakdownList from '@/components/billing/ChargeBreakdownList.vue'
import TrialCreditCard from '@/components/billing/TrialCreditCard.vue'
import LowBalanceAlertCard from '@/components/billing/LowBalanceAlertCard.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { billingApi, walletTypeText } from '@/lib/billing'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/** The wallet's history: every top-up, hourly charge, give-back and refund, newest first, with the balance after it. */
const auth = useAuth()
const org = computed(() => auth.organization!.id)
const { data, error, fetchNextPage, hasNextPage, isFetchingNextPage } = useInfiniteQuery({
  queryKey: computed(() => ['wallet-transactions', org.value]),
  queryFn: ({ pageParam }) => billingApi.walletTransactions(org.value, pageParam),
  initialPageParam: null as string | null,
  getNextPageParam: (last) => last.next_cursor,
  enabled: computed(() => auth.can('billing.view')),
})
const rows = computed(() => data.value?.pages.flatMap((p) => p.data) ?? [])
const when = dateTimeText
// An hourly charge opens to what it paid for (CloudBill's breakdown, fetched when opened).
const opened = ref<string | null>(null)
const { data: breakdown, isFetching: loadingBreakdown } = useQuery({ queryKey: computed(() => ['wallet-breakdown', org.value, opened.value]),
  queryFn: () => billingApi.walletBreakdown(org.value, opened.value!), enabled: computed(() => !!opened.value), staleTime: Infinity })
// CloudBill's reasons name its internal ids ("…by payment 01a2… (tax invoice 01a2…)"): customers don't need them.
const plain = (text: string) => text.replace(/\s*\((?:tax invoice|invoice)\s+[0-9a-f-]{36}\)/gi, '').replace(/\s+[0-9a-f]{8}-[0-9a-f-]{27}\b/gi, '').replace(/paid by payment$/i, 'paid online').trim()
const expandable = (type: string) => type === 'charge' || type === 'charge_release'
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Wallet">
      <template #description>Funds you added and what your services used, hour by hour.</template>
    </PageHeader>
    <Alert v-if="!auth.can('billing.view')"><AlertDescription>Your role doesn't include billing. Ask an owner or admin.</AlertDescription></Alert>
    <template v-else>
      <BalanceCard />
      <LowBalanceAlertCard />
      <TrialCreditCard />
      <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
      <Skeleton v-else-if="!data" class="h-64 rounded-[22px]" />
      <section v-else-if="!rows.length" class="rounded-[22px] border bg-card p-10 text-center text-muted-foreground">Nothing yet. Add funds to get started.</section>
      <section v-else class="rounded-[22px] border bg-card">
        <div class="overflow-x-auto">
          <table class="list-table min-w-[680px]">
            <thead>
              <tr><th>When</th><th>What</th><th class="text-right">Amount</th><th class="text-right">Balance</th></tr>
            </thead>
            <tbody>
              <template v-for="t in rows" :key="t.id">
              <tr :class="expandable(t.type) ? 'cursor-pointer hover:bg-muted/40' : ''" @click="expandable(t.type) && (opened = opened === t.id ? null : t.id)">
                <td class="whitespace-nowrap">{{ when(t.occurred_at) }}</td>
                <td><span class="font-medium">{{ walletTypeText[t.type] ?? t.type }}</span>
                  <button v-if="expandable(t.type)" type="button" class="ml-2 inline-flex items-center gap-0.5 text-[12px] font-semibold text-primary" :aria-expanded="opened === t.id">
                    What it paid for <ChevronDown class="size-3.5 transition-transform" :class="opened === t.id ? 'rotate-180' : ''" aria-hidden="true" /></button><p v-if="t.description && !['charge', 'charge_release'].includes(t.type)" class="text-[12px] text-muted-foreground">{{ plain(t.description) }}</p></td>
                <td class="text-right font-mono" :class="t.amount.amount.startsWith('-') ? '' : 'text-success-foreground'">{{ t.amount.amount.startsWith('-') ? '−' + formatMoney(t.amount.amount.slice(1), t.amount.currency) : '+' + formatMoney(t.amount.amount, t.amount.currency) }}</td>
                <td class="text-right font-mono">{{ formatMoney(t.balance_after.amount, t.balance_after.currency) }}</td>
              </tr>
              <tr v-if="opened === t.id" class="bg-muted/30">
                <td colspan="4" class="px-6 py-4">
                  <p v-if="loadingBreakdown" class="text-sm text-muted-foreground">Loading…</p>
                  <ChargeBreakdownList v-else-if="breakdown" :breakdown="breakdown" />
                </td>
              </tr>
              </template>
            </tbody>
          </table>
        </div>
        <div v-if="hasNextPage" class="border-t p-4 text-center"><Button variant="outline" :disabled="isFetchingNextPage" @click="fetchNextPage()">{{ isFetchingNextPage ? 'Loading…' : 'Show earlier' }}</Button></div>
      </section>
    </template>
  </div>
</template>
