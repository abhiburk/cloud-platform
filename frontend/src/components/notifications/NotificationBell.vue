<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Bell } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { RouterLink, useRouter } from 'vue-router'

import NotificationItem from '@/components/notifications/NotificationItem.vue'
import { Button } from '@/components/ui/button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { notificationsApi, useUnreadCount, type PortalNotification } from '@/lib/notifications'
import { useAuth } from '@/stores/auth'

/** The top bar's bell: unread count, the latest few, mark all read, and the way to the full inbox. */
const auth = useAuth()
const router = useRouter()
const queries = useQueryClient()
const org = computed(() => auth.organization?.id)
const open = ref(false)
const { data: unread } = useUnreadCount(org)
const { data: latest, isPending } = useQuery({
  queryKey: computed(() => ['notifications', org.value, 'latest']),
  queryFn: () => notificationsApi.list(org.value, { per_page: 6 }),
  enabled: open,
})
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
const badge = computed(() => (unread.value ?? 0) > 9 ? '9+' : String(unread.value ?? 0))
</script>

<template>
  <DropdownMenu v-model:open="open">
    <DropdownMenuTrigger as-child>
      <!-- Same height, border and corners as the wallet chip beside it. -->
      <Button variant="outline" size="icon" class="relative size-9 rounded-lg bg-card shadow-none" :aria-label="unread ? `Notifications, ${unread} unread` : 'Notifications'">
        <Bell class="size-4" aria-hidden="true" />
        <span v-if="unread" class="absolute -top-1.5 -right-1.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-destructive ring-2 ring-background px-1 text-[10px] leading-none font-bold text-white" aria-hidden="true">{{ badge }}</span>
      </Button>
    </DropdownMenuTrigger>
    <DropdownMenuContent align="end" class="w-[min(380px,calc(100vw-24px))] p-0">
      <div class="flex items-center gap-2 border-b px-4 py-3">
        <p class="mr-auto font-semibold">Notifications</p>
        <button v-if="unread" type="button" class="text-[13px] font-semibold text-primary hover:underline" @click.prevent="readAll">Mark all as read</button>
      </div>
      <div class="max-h-[420px] overflow-y-auto p-1">
        <p v-if="isPending" class="px-3 py-6 text-center text-sm text-muted-foreground">Loading…</p>
        <p v-else-if="!latest?.data.length" class="px-3 py-8 text-center text-sm text-muted-foreground">Nothing yet. Alerts about your machines, billing and account show up here.</p>
        <DropdownMenuItem v-for="n in latest?.data ?? []" :key="n.id" class="rounded-lg p-3" @select="openOne(n)">
          <NotificationItem :notification="n" compact />
        </DropdownMenuItem>
      </div>
      <div class="flex border-t">
        <DropdownMenuItem as-child class="flex-1 justify-center rounded-none py-3 text-[13px] font-semibold"><RouterLink :to="{ name: 'notifications.index' }">See all</RouterLink></DropdownMenuItem>
        <DropdownMenuItem as-child class="flex-1 justify-center rounded-none border-l py-3 text-[13px] font-semibold"><RouterLink :to="{ name: 'account', params: { tab: 'notifications' } }">Settings</RouterLink></DropdownMenuItem>
      </div>
    </DropdownMenuContent>
  </DropdownMenu>
</template>
