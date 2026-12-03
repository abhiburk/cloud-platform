<script setup lang="ts">
import PageHeader from '@/components/layout/PageHeader.vue'
import { useInfiniteQuery } from '@tanstack/vue-query'
import { refDebounced } from '@vueuse/core'
import { computed, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'

import DebitNotesSection from '@/components/billing/DebitNotesSection.vue'
import InvoiceTable from '@/components/billing/InvoiceTable.vue'
import SearchBox from '@/components/compute/SearchBox.vue'
import SectionTabs from '@/components/layout/SectionTabs.vue'
import FilterTabs from '@/components/compute/FilterTabs.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { billingApi, useSpend } from '@/lib/billing'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/**
 * Billing documents, newest first, a page at a time, in two lists: tax invoices (top-ups, invoices, instalments) and
 * usage statements (prepaid usage, not tax invoices: GST was charged on the top-up). Both live in the URL.
 */
const auth = useAuth()
const route = useRoute()
const router = useRouter()
const org = computed(() => auth.organization!.id)
const { data: spend } = useSpend(computed(() => auth.organization?.id), computed(() => auth.can('billing.view')))
type Filter = 'all' | 'open' | 'paid' | 'void'
type DocType = 'tax' | 'statements'
const docType = computed<DocType>({
  get: () => (route.query.type === 'statements' ? 'statements' : 'tax'),
  set: (v) => router.replace({ query: v === 'tax' ? {} : { type: v } }),   // the status filter is for tax invoices only
})
const filter = computed<Filter>({
  get: () => (docType.value === 'tax' && ['open', 'paid', 'void'].includes(String(route.query.status)) ? (String(route.query.status) as Filter) : 'all'),
  set: (v) => router.replace({ query: { ...(docType.value === 'tax' ? {} : { type: docType.value }), ...(v === 'all' ? {} : { status: v }) } }),
})
// Searched by CloudBill (part of the number), once typing pauses.
const search = ref('')
const query = refDebounced(computed(() => search.value.trim()), 300)
const { data, error, fetchNextPage, hasNextPage, isFetchingNextPage } = useInfiniteQuery({
  queryKey: computed(() => ['invoices', org.value, docType.value, filter.value, query.value]),
  queryFn: ({ pageParam }) => billingApi.invoices(org.value, filter.value === 'all' ? null : filter.value, pageParam, docType.value, query.value),
  initialPageParam: null as string | null,
  getNextPageParam: (last) => last.next_cursor,
  enabled: computed(() => auth.can('billing.view')),
})
const invoices = computed(() => data.value?.pages.flatMap((p) => p.data) ?? [])
const tabs = [{ value: 'all' as const, label: 'All' }, { value: 'open' as const, label: 'Due' }, { value: 'paid' as const, label: 'Paid' }, { value: 'void' as const, label: 'Void' }]
const types = [{ value: 'tax' as const, label: 'Tax invoices' }, { value: 'statements' as const, label: 'Usage statements' }]
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Invoices">
      <template #description>{{ docType === 'tax' ? 'Tax invoices: for top-ups (GST charged when you add funds) and for what you use on credit. Corrections come as credit notes.' : 'Usage statements: what your prepaid usage cost each month, paid from your wallet. Not tax invoices: the GST was on your top-ups.' }}</template>
    </PageHeader>
    <Alert v-if="!auth.can('billing.view')"><AlertDescription>Your role doesn't include billing. Ask an owner or admin.</AlertDescription></Alert>
    <template v-else>
      <!-- Status chips only for tax invoices: a usage statement is settled from the wallet when it is issued. -->
      <div class="flex flex-wrap items-center gap-3">
        <SectionTabs v-model="docType" :options="types" label="Document type" />
        <FilterTabs v-if="docType === 'tax'" v-model="filter" :options="tabs" label="Filter by status" class="min-w-0 flex-[1_1_100%] sm:flex-1" />
        <SearchBox v-model="search" label="Search by number" placeholder="Search by number" class="md:ml-auto" />
      </div>
      <DebitNotesSection v-if="docType === 'tax' && !query" :org="org" />
      <!-- Statements are issued at the end of the billing period; until then, what the hourly charges have covered so far. -->
      <section v-if="docType === 'statements' && !query && spend && Number(spend.total.amount) > 0" class="flex flex-wrap items-center gap-4 rounded-[22px] border bg-card p-5">
        <div class="min-w-0 flex-1">
          <p class="font-semibold">This period, in progress</p>
          <p class="text-sm text-muted-foreground">Your usage so far, charged from your wallet hour by hour. Its statement is issued when the billing period ends.</p>
        </div>
        <p class="font-mono text-lg font-semibold">{{ formatMoney(spend.total.amount, spend.total.currency) }}<span class="ml-1 font-sans text-[13px] font-normal text-muted-foreground">before tax</span></p>
        <RouterLink :to="{ name: 'wallet-transactions.index' }" class="text-sm font-semibold text-primary hover:underline">Wallet history</RouterLink>
      </section>
      <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
      <Skeleton v-else-if="!data" class="h-64 rounded-[22px]" />
      <section v-else-if="!invoices.length" class="rounded-[22px] border bg-card p-10 text-center text-muted-foreground">{{ query ? 'Nothing matches your search.' : filter !== 'all' ? 'Nothing here.' : docType === 'statements' ? 'No usage statements yet: the first one comes after your first month of prepaid usage.' : 'No tax invoices yet.' }}</section>
      <section v-else class="rounded-[22px] border bg-card">
        <InvoiceTable :org="org" :invoices="invoices" />
        <div v-if="hasNextPage" class="border-t p-4 text-center"><Button variant="outline" :disabled="isFetchingNextPage" @click="fetchNextPage()">{{ isFetchingNextPage ? 'Loading…' : 'Show older invoices' }}</Button></div>
      </section>
    </template>
  </div>
</template>
