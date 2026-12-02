<script setup lang="ts">
import PageHeader from '@/components/layout/PageHeader.vue'
import { dateTimeText } from '@/lib/dates'
import { useInfiniteQuery } from '@tanstack/vue-query'
import { computed } from 'vue'

import BalanceCard from '@/components/billing/BalanceCard.vue'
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
              <tr v-for="t in rows" :key="t.id">
                <td class="whitespace-nowrap">{{ when(t.occurred_at) }}</td>
                <td><span class="font-medium">{{ walletTypeText[t.type] ?? t.type }}</span><p v-if="t.description && !['charge', 'charge_release'].includes(t.type)" class="text-[12px] text-muted-foreground">{{ t.description }}</p></td>
                <td class="text-right font-mono" :class="t.amount.amount.startsWith('-') ? '' : 'text-success-foreground'">{{ t.amount.amount.startsWith('-') ? '−' + formatMoney(t.amount.amount.slice(1), t.amount.currency) : '+' + formatMoney(t.amount.amount, t.amount.currency) }}</td>
                <td class="text-right font-mono">{{ formatMoney(t.balance_after.amount, t.balance_after.currency) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <div v-if="hasNextPage" class="border-t p-4 text-center"><Button variant="outline" :disabled="isFetchingNextPage" @click="fetchNextPage()">{{ isFetchingNextPage ? 'Loading…' : 'Show earlier' }}</Button></div>
      </section>
    </template>
  </div>
</template>
