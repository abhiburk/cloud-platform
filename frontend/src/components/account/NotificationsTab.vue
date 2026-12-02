<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Lock } from 'lucide-vue-next'
import { computed } from 'vue'
import { toast } from 'vue-sonner'

import SectionHeader from '@/components/layout/SectionHeader.vue'
import { Skeleton } from '@/components/ui/skeleton'
import { Switch } from '@/components/ui/switch'
import { api, errorMessage } from '@/lib/api'
import { notificationsApi, type NotificationSetting } from '@/lib/notifications'
import { useAuth } from '@/stores/auth'

/**
 * Which notifications reach you, by email and in the portal's inbox, for the organization you're in. Security always
 * reaches you; product news is email only and the same in every organization.
 */
const auth = useAuth()
const queries = useQueryClient()
const org = computed(() => auth.organization?.id)
const { data: settings } = useQuery({
  queryKey: computed(() => ['notification-settings', org.value]),
  queryFn: () => notificationsApi.settings(org.value!),
  enabled: computed(() => !!org.value),
})
async function change(s: NotificationSetting, channel: 'email' | 'portal', on: boolean): Promise<void> {
  try {
    if (s.category === 'product') {
      await api.patch('/api/v1/me', { preferences: { product_news: on } })
      await auth.fetchUser()
      await queries.invalidateQueries({ queryKey: ['notification-settings', org.value] })
    } else {
      queries.setQueryData(['notification-settings', org.value], await notificationsApi.saveSettings(org.value!, { [s.category]: { [channel]: on } }))
    }
    toast.success('Saved')
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
</script>

<template>
  <section class="flex flex-col gap-5 rounded-[22px] border bg-card p-6">
    <SectionHeader title="Notifications" :hint="`What reaches you by email and in the inbox (the bell), for ${auth.organization?.name ?? 'this organization'}. Invoices and receipts are emailed to your billing contacts.`" />
    <Skeleton v-if="!settings" class="h-64 rounded-2xl" />
    <!-- A list, not a table: on a phone each category wraps, its two switches under the words. -->
    <ul v-else class="divide-y">
      <li v-for="s in settings" :key="s.category" class="flex flex-wrap items-start gap-x-6 gap-y-3 py-4">
        <div class="min-w-0 flex-[1_1_240px]">
          <p class="flex items-center gap-1.5 font-semibold">{{ s.label }}<Lock v-if="s.locked" class="size-3.5 text-muted-foreground" aria-label="Always on" /></p>
          <p class="text-[13px] text-muted-foreground">{{ s.description }}</p>
        </div>
        <div class="flex shrink-0 items-center gap-5 text-[13px]">
          <label class="flex items-center gap-2"><span class="text-muted-foreground">Email</span>
            <Switch :model-value="s.email" :disabled="s.locked" :aria-label="`${s.label} by email`" @update:model-value="(v: boolean) => change(s, 'email', v)" /></label>
          <label v-if="s.portal_available" class="flex items-center gap-2"><span class="text-muted-foreground">Inbox</span>
            <Switch :model-value="s.portal" :disabled="s.locked" :aria-label="`${s.label} in the inbox`" @update:model-value="(v: boolean) => change(s, 'portal', v)" /></label>
          <span v-else class="flex items-center gap-2 text-muted-foreground" title="Email only">Inbox <span class="w-8 text-center">—</span></span>
        </div>
      </li>
    </ul>
    <p class="text-[12px] text-muted-foreground">Settings for resources, billing alerts and team are per organization; switch organization to change another's.</p>
  </section>
</template>
