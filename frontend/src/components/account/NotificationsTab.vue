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
    <div v-else class="overflow-x-auto">
      <table class="w-full min-w-[460px] text-sm">
        <thead><tr class="text-left text-[12px] text-muted-foreground"><th class="py-2 font-semibold">Category</th><th class="w-20 text-center font-semibold">Email</th><th class="w-20 text-center font-semibold">Inbox</th></tr></thead>
        <tbody>
          <tr v-for="s in settings" :key="s.category" class="border-t align-top">
            <td class="py-3.5 pr-4">
              <p class="flex items-center gap-1.5 font-semibold">{{ s.label }}<Lock v-if="s.locked" class="size-3.5 text-muted-foreground" aria-label="Always on" /></p>
              <p class="text-[13px] text-muted-foreground">{{ s.description }}</p>
            </td>
            <td class="py-3.5 text-center"><Switch :model-value="s.email" :disabled="s.locked" :aria-label="`${s.label} by email`" @update:model-value="(v: boolean) => change(s, 'email', v)" /></td>
            <td class="py-3.5 text-center">
              <Switch v-if="s.portal_available" :model-value="s.portal" :disabled="s.locked" :aria-label="`${s.label} in the inbox`" @update:model-value="(v: boolean) => change(s, 'portal', v)" />
              <span v-else class="text-muted-foreground" title="Email only">—</span>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <p class="text-[12px] text-muted-foreground">Settings for resources, billing alerts and team are per organization; switch organization to change another's.</p>
  </section>
</template>
