<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { Archive, Plus } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { RouterLink } from 'vue-router'

import CountryFlag from '@/components/catalog/CountryFlag.vue'
import SearchBox from '@/components/compute/SearchBox.vue'
import StatusBadge from '@/components/compute/StatusBadge.vue'
import ViewToggle from '@/components/compute/ViewToggle.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { dateText, dateTimeText, sinceText } from '@/lib/dates'
import { bucketsApi, policyText, sizeText, type Bucket } from '@/lib/objectStorage'
import { matches } from '@/lib/search'
import { useViewMode } from '@/lib/viewMode'
import { useAuth } from '@/stores/auth'

/** The organization's object storage buckets, as cards or a table (as machines). Polls while one is being made. */
const auth = useAuth()
const org = computed(() => auth.organization!.id)
const view = useViewMode('buckets')
const { data: buckets, error } = useQuery({
  queryKey: computed(() => ['buckets', org.value]),
  queryFn: () => bucketsApi.list(org.value),
  refetchInterval: (q) => (q.state.data?.some((b) => b.busy) ? 3000 : false),
})
const search = ref('')
const shown = computed(() => (buckets.value ?? []).filter((b) => matches(search.value, b.name, b.region.name)))
const gone = (b: Bucket) => ['deleted', 'failed'].includes(b.status)
const used = (b: Bucket) => `${sizeText(b.size_bytes)}${b.quota_gb ? ` of ${b.quota_gb} GB` : ''}`
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Object storage">
      <template #description><span>S3-compatible buckets: store files and backups, and reach them with any S3 tool.</span></template>
      <template #actions>
        <Button v-if="auth.can('resources.manage')" as-child><RouterLink :to="{ name: 'buckets.create' }"><Plus class="size-4" aria-hidden="true" /><span class="hidden sm:inline">New bucket</span><span class="sm:hidden">New</span></RouterLink></Button>
      </template>
    </PageHeader>

    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <div v-else-if="!buckets" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3"><Skeleton v-for="i in 3" :key="i" class="h-44 rounded-[22px]" /></div>
    <section v-else-if="!buckets.length" class="flex flex-col items-center gap-3 rounded-[22px] border bg-card p-10 text-center">
      <span class="flex size-12 items-center justify-center rounded-2xl bg-secondary text-primary"><Archive class="size-6" aria-hidden="true" /></span>
      <h2 class="text-lg font-bold">No buckets yet</h2>
      <p class="max-w-md text-sm text-muted-foreground">Make a bucket, then use its endpoint and keys with the AWS CLI, s3cmd, rclone or your application.</p>
      <Button v-if="auth.can('resources.manage')" as-child class="mt-1"><RouterLink :to="{ name: 'buckets.create' }">Create your first bucket</RouterLink></Button>
    </section>
    <template v-else>
      <div class="flex flex-wrap items-center justify-end gap-3">
        <SearchBox v-model="search" label="Search buckets" class="min-w-0 flex-1 md:flex-none" />
        <ViewToggle v-model="view" class="shrink-0" />
      </div>
      <p v-if="!shown.length" class="text-muted-foreground">Nothing matches your search.</p>
      <div v-else-if="view === 'cards'" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
        <article v-for="b in shown" :key="b.id" class="relative flex min-w-0 flex-col gap-3 rounded-[22px] border bg-card p-6 transition-colors hover:border-primary/40" :class="gone(b) ? 'opacity-70' : ''">
          <div class="flex items-center gap-3">
            <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-secondary text-primary"><Archive class="size-5" aria-hidden="true" /></span>
            <div class="min-w-0 flex-1">
              <RouterLink :to="{ name: 'buckets.show', params: { bucket: b.id } }" class="block truncate font-mono text-base font-semibold after:absolute after:inset-0 after:rounded-[22px]">{{ b.name }}</RouterLink>
              <p class="flex items-center gap-1.5 text-[13px] text-muted-foreground"><CountryFlag :code="b.region.country_code" size="sm" />{{ b.region.name }} · {{ policyText[b.policy] }}</p>
            </div>
            <StatusBadge :status="b.status" :busy="b.busy" />
          </div>
          <p class="font-mono text-xl font-semibold tracking-tight">{{ used(b) }}</p>
          <p v-if="b.failure_message && gone(b)" class="text-[13px] text-destructive">{{ b.failure_message }}</p>
          <p class="mt-auto truncate text-[13px] text-muted-foreground" :title="dateTimeText(b.created_at)">Created {{ dateText(b.created_at) }} · {{ sinceText(b.created_at) }}</p>
        </article>
      </div>
      <section v-else class="overflow-x-auto rounded-[22px] border bg-card">
        <table class="list-table min-w-[760px]">
          <thead><tr><th>Bucket</th><th>Status</th><th>Used</th><th>Access</th><th>Created</th></tr></thead>
          <tbody>
            <tr v-for="b in shown" :key="b.id" :class="gone(b) ? 'opacity-60' : ''">
              <td><RouterLink :to="{ name: 'buckets.show', params: { bucket: b.id } }" class="font-mono font-semibold hover:underline">{{ b.name }}</RouterLink><span class="sub">{{ b.region.name }}</span></td>
              <td><StatusBadge :status="b.status" :busy="b.busy" /></td>
              <td class="font-mono">{{ used(b) }}</td>
              <td>{{ policyText[b.policy] }}<span v-if="b.versioning" class="sub">versioning</span></td>
              <td class="whitespace-nowrap" :title="dateTimeText(b.created_at)">{{ dateText(b.created_at) }}<span class="sub">{{ sinceText(b.created_at) }}</span></td>
            </tr>
          </tbody>
        </table>
      </section>
    </template>
  </div>
</template>
