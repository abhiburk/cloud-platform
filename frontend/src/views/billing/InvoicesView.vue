<script setup lang="ts">
import PageHeader from '@/components/layout/PageHeader.vue'
import { useInfiniteQuery } from '@tanstack/vue-query'
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'

import InvoiceTable from '@/components/billing/InvoiceTable.vue'
import FilterTabs from '@/components/compute/FilterTabs.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { billingApi } from '@/lib/billing'
import { useAuth } from '@/stores/auth'

/** Every invoice, newest first, 25 at a time; the filter lives in the URL (?status=open) so links can point at it. */
const auth = useAuth()
const route = useRoute()
const router = useRouter()
const org = computed(() => auth.organization!.id)
type Filter = 'all' | 'open' | 'paid' | 'void'
const filter = computed<Filter>({
  get: () => (['open', 'paid', 'void'].includes(String(route.query.status)) ? (String(route.query.status) as Filter) : 'all'),
  set: (v) => router.replace({ query: v === 'all' ? {} : { status: v } }),
})
const { data, error, fetchNextPage, hasNextPage, isFetchingNextPage } = useInfiniteQuery({
  queryKey: computed(() => ['invoices', org.value, filter.value]),
  queryFn: ({ pageParam }) => billingApi.invoices(org.value, filter.value === 'all' ? null : filter.value, pageParam),
  initialPageParam: null as string | null,
  getNextPageParam: (last) => last.next_cursor,
  enabled: computed(() => auth.can('billing.view')),
})
const invoices = computed(() => data.value?.pages.flatMap((p) => p.data) ?? [])
const tabs = [{ value: 'all' as const, label: 'All' }, { value: 'open' as const, label: 'Due' }, { value: 'paid' as const, label: 'Paid' }, { value: 'void' as const, label: 'Void' }]
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Invoices">
      <template #description>Tax invoices for what you used, newest first. Corrections come as credit notes on the invoice.</template>
    </PageHeader>
    <Alert v-if="!auth.can('billing.view')"><AlertDescription>Your role doesn't include billing. Ask an owner or admin.</AlertDescription></Alert>
    <template v-else>
      <FilterTabs v-model="filter" :options="tabs" label="Filter invoices" />
      <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
      <Skeleton v-else-if="!data" class="h-64 rounded-[22px]" />
      <section v-else-if="!invoices.length" class="rounded-[22px] border bg-card p-10 text-center text-muted-foreground">{{ filter === 'all' ? 'No invoices yet. Your first one arrives at the end of your billing period.' : 'No invoices here.' }}</section>
      <section v-else class="rounded-[22px] border bg-card">
        <InvoiceTable :org="org" :invoices="invoices" />
        <div v-if="hasNextPage" class="border-t p-4 text-center"><Button variant="outline" :disabled="isFetchingNextPage" @click="fetchNextPage()">{{ isFetchingNextPage ? 'Loading…' : 'Show older invoices' }}</Button></div>
      </section>
    </template>
  </div>
</template>
