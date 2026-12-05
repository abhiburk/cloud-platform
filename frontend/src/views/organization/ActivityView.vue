<script setup lang="ts">
import { useInfiniteQuery } from '@tanstack/vue-query'
import { refDebounced } from '@vueuse/core'
import { computed, ref } from 'vue'

import SearchBox from '@/components/compute/SearchBox.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { api, errorMessage } from '@/lib/api'
import { dateTimeShort, dateTimeText } from '@/lib/dates'
import { useAuth } from '@/stores/auth'

/**
 * Who did what in the organization, newest first (owners and admins): created, changed or deleted, by a member, an
 * API token or staff acting for you, with what changed. Filtered by kind of item, searched by its name. Kept a year.
 */
export interface ActivityEntry {
  id: string
  at: string
  actor_type: 'user' | 'token' | 'staff'
  actor: string
  action: 'created' | 'changed' | 'deleted'
  type: string
  item: string
  changes: Record<string, [unknown, unknown]>
  ip: string | null
}
interface ActivityPage { data: ActivityEntry[]; next_cursor: string | null; types: string[] }

const auth = useAuth()
const org = computed(() => auth.organization!.id)
const allowed = computed(() => auth.can('members.manage'))
const type = ref('all')
const search = ref('')
const query = refDebounced(computed(() => search.value.trim()), 300)
const { data, error, fetchNextPage, hasNextPage, isFetchingNextPage } = useInfiniteQuery({
  queryKey: computed(() => ['activity', org.value, type.value, query.value]),
  queryFn: async ({ pageParam }) => (await api.get<ActivityPage>(`/api/v1/organizations/${org.value}/activity`, {
    params: { cursor: pageParam ?? undefined, type: type.value === 'all' ? undefined : type.value, q: query.value || undefined },
  })).data,
  initialPageParam: null as string | null,
  getNextPageParam: (last) => last.next_cursor,
  enabled: allowed,
})
const entries = computed(() => data.value?.pages.flatMap((p) => p.data) ?? [])
const types = computed(() => data.value?.pages[0]?.types ?? [])

const verb = (e: ActivityEntry) => ({ created: 'created', changed: 'changed', deleted: 'deleted' })[e.action]
const plain = (v: unknown) => (v === null || v === undefined || v === '' ? '—' : typeof v === 'boolean' ? (v ? 'on' : 'off') : String(v))
const label = (field: string) => field.split('_').join(' ')
/** "name: Website → Web shop", or just the field when only the fact of a change is kept. */
const changeText = (e: ActivityEntry) => Object.entries(e.changes).map(([field, [from, to]]) =>
  from === null && to === null ? label(field) : `${label(field)}: ${plain(from)} → ${plain(to)}`).join(' · ')
const tone = (e: ActivityEntry) => (e.action === 'deleted' ? 'text-destructive' : e.action === 'created' ? 'text-emerald-700 dark:text-emerald-400' : 'text-foreground')
</script>

<template>
  <div class="flex flex-col gap-5">
    <PageHeader title="Activity">
      <template #description>Who did what in {{ auth.organization?.name }}, newest first. Kept for a year.</template>
    </PageHeader>
    <Alert v-if="!allowed"><AlertDescription>Only owners and admins see the activity.</AlertDescription></Alert>
    <template v-else>
      <div class="flex flex-wrap items-center gap-3">
        <Select v-model="type">
          <SelectTrigger class="w-full bg-card data-[size=default]:h-10 md:w-56" aria-label="Kind of item"><SelectValue /></SelectTrigger>
          <SelectContent class="max-h-72">
            <SelectItem value="all">Everything</SelectItem>
            <SelectItem v-for="t in types" :key="t" :value="t">{{ t.charAt(0).toUpperCase() + t.slice(1) }}s</SelectItem>
          </SelectContent>
        </Select>
        <SearchBox v-model="search" label="Search activity" placeholder="Item name" class="min-w-0 flex-1 md:max-w-xs" />
      </div>
      <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
      <Skeleton v-else-if="!data" class="h-64 rounded-[22px]" />
      <section v-else-if="!entries.length" class="rounded-[22px] border bg-card p-10 text-center text-muted-foreground">{{ query || type !== 'all' ? 'Nothing matches.' : 'Nothing yet: what people do here will show up.' }}</section>
      <section v-else class="overflow-hidden rounded-[22px] border bg-card">
        <!-- Desktop: a table; phones: each entry as a block. -->
        <table class="list-table hidden md:table">
          <thead><tr><th>When</th><th>Who</th><th>What</th><th>Changes</th></tr></thead>
          <tbody>
            <tr v-for="e in entries" :key="e.id" :data-activity="e.id">
              <td class="whitespace-nowrap">{{ dateTimeText(e.at) }}<p v-if="e.ip" class="font-mono text-[12px] text-muted-foreground">{{ e.ip }}</p></td>
              <td>{{ e.actor }}</td>
              <td><span class="font-semibold" :class="tone(e)">{{ verb(e) }}</span> {{ e.type }} <span class="font-medium">{{ e.item }}</span></td>
              <td class="text-[13px] text-muted-foreground">{{ changeText(e) || '—' }}</td>
            </tr>
          </tbody>
        </table>
        <ul class="divide-y md:hidden">
          <li v-for="e in entries" :key="e.id" class="flex flex-col gap-1 px-4 py-3.5 text-sm">
            <p><span class="font-semibold" :class="tone(e)">{{ verb(e) }}</span> {{ e.type }} <span class="font-medium">{{ e.item }}</span></p>
            <p class="text-[12.5px] text-muted-foreground">{{ e.actor }} · {{ dateTimeShort(e.at) }}</p>
            <p v-if="changeText(e)" class="text-[12.5px] text-muted-foreground">{{ changeText(e) }}</p>
          </li>
        </ul>
        <div v-if="hasNextPage" class="border-t p-4 text-center"><Button variant="outline" :disabled="isFetchingNextPage" @click="fetchNextPage()">{{ isFetchingNextPage ? 'Loading…' : 'Show older activity' }}</Button></div>
      </section>
    </template>
  </div>
</template>
