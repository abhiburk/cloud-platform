<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Settings2 } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { RouterLink, useRouter } from 'vue-router'

import FilterTabs from '@/components/compute/FilterTabs.vue'
import ListPager from '@/components/layout/ListPager.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import NotificationItem from '@/components/notifications/NotificationItem.vue'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { notificationsApi, type PortalNotification } from '@/lib/notifications'
import { useAuth } from '@/stores/auth'

/** Every notification for the organization you're in, plus your own (security): all or unread, ten a page. */
const auth = useAuth()
const router = useRouter()
const queries = useQueryClient()
const org = computed(() => auth.organization?.id)
const filter = ref<'all' | 'unread'>('all')
const page = ref(1)
watch(filter, () => { page.value = 1 })
const { data } = useQuery({
  queryKey: computed(() => ['notifications', org.value, 'page', filter.value, page.value]),
  queryFn: () => notificationsApi.list(org.value, { status: filter.value, page: page.value }),
})
const tabs = computed(() => [
  { value: 'all' as const, label: 'All', count: data.value?.meta.counts.all },
  { value: 'unread' as const, label: 'Unread', count: data.value?.meta.counts.unread },
])
const changed = () => queries.invalidateQueries({ queryKey: ['notifications', org.value] })
async function openOne(n: PortalNotification): Promise<void> {
  if (!n.read_at) await notificationsApi.read(n.id)
  await changed()
  if (n.link) await router.push(n.link)
}
async function readAll(): Promise<void> {
  await notificationsApi.readAll(org.value)
  await changed()
}
</script>

<template>
  <div class="flex flex-col gap-5">
    <PageHeader title="Notifications" description="Alerts about your machines, billing, support tickets, team and account. Choose what reaches you by email in Settings.">
      <template #actions>
        <Button v-if="data?.meta.counts.unread" variant="outline" @click="readAll"><span class="hidden sm:inline">Mark all as read</span><span class="sm:hidden">Read all</span></Button>
        <Button as-child variant="outline" ><RouterLink :to="{ name: 'account', params: { tab: 'notifications' } }"><Settings2 class="size-4" aria-hidden="true" /><span class="hidden sm:inline">Settings</span></RouterLink></Button>
      </template>
    </PageHeader>
    <FilterTabs v-model="filter" :options="tabs" label="Filter notifications" />
    <Skeleton v-if="!data" class="h-64 rounded-[22px]" />
    <section v-else-if="!data.data.length" class="rounded-[22px] border bg-card p-10 text-center text-sm text-muted-foreground">
      {{ filter === 'unread' ? 'All caught up: nothing unread.' : 'Nothing yet. Alerts about your machines, billing and account show up here.' }}
    </section>
    <ul v-else class="divide-y overflow-hidden rounded-[22px] border bg-card">
      <li v-for="n in data.data" :key="n.id">
        <button type="button" class="w-full px-5 py-4 text-left hover:bg-muted/60" :class="n.read_at ? '' : 'bg-accent/40'" @click="openOne(n)">
          <NotificationItem :notification="n" />
        </button>
      </li>
    </ul>
    <ListPager v-if="data" v-model="page" :meta="data.meta" label="Notifications" />
  </div>
</template>
