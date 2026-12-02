<script setup lang="ts">
import { Bell, Fingerprint, KeyRound, Laptop, Palette, ShieldCheck, Timer, UserRound, UserX } from 'lucide-vue-next'
import { computed } from 'vue'
import { RouterLink, useRoute } from 'vue-router'

import AppearanceTab from '@/components/account/AppearanceTab.vue'
import DeleteAccountTab from '@/components/account/DeleteAccountTab.vue'
import NotificationsTab from '@/components/account/NotificationsTab.vue'
import PasskeysCard from '@/components/account/PasskeysCard.vue'
import PasswordTab from '@/components/account/PasswordTab.vue'
import ProfileTab from '@/components/account/ProfileTab.vue'
import SessionsCard from '@/components/account/SessionsCard.vue'
import TimeZoneTab from '@/components/account/TimeZoneTab.vue'
import TwoStepCard from '@/components/account/TwoStepCard.vue'

/**
 * Your own settings (not the organization's): one tab per topic, each with its own address (/account/<tab>). Tabs run
 * down the side on wide screens and across the top on phones; the chosen one fills the rest of the width.
 */
const tabs = [
  { key: 'profile', label: 'Profile', icon: UserRound, component: ProfileTab },
  { key: 'time-zone', label: 'Time zone', icon: Timer, component: TimeZoneTab },
  { key: 'password', label: 'Password', icon: KeyRound, component: PasswordTab },
  { key: 'two-step', label: 'Two-step sign-in', icon: ShieldCheck, component: TwoStepCard },
  { key: 'passkeys', label: 'Passkeys', icon: Fingerprint, component: PasskeysCard },
  { key: 'devices', label: 'Devices', icon: Laptop, component: SessionsCard },
  { key: 'notifications', label: 'Notifications', icon: Bell, component: NotificationsTab },
  { key: 'appearance', label: 'Appearance', icon: Palette, component: AppearanceTab },
  { key: 'delete', label: 'Delete account', icon: UserX, component: DeleteAccountTab },
] as const
const route = useRoute()
const active = computed(() => tabs.find((t) => t.key === route.params.tab) ?? tabs[0])
</script>

<template>
  <div class="flex flex-col gap-6">
    <div>
      <h1 class="text-[26px] font-bold tracking-tight">Account settings</h1>
      <p class="mt-1 text-muted-foreground">Your own details and how you sign in. The organization and its billing profile are under Organization.</p>
    </div>
    <div class="grid items-start gap-6 md:grid-cols-[220px_minmax(0,1fr)]">
      <nav aria-label="Account settings" class="-mx-1 flex gap-1 overflow-x-auto px-1 pb-1 md:sticky md:top-6 md:flex-col md:overflow-visible md:pb-0">
        <RouterLink v-for="t in tabs" :key="t.key" :to="{ name: 'account', params: { tab: t.key } }" :aria-current="active.key === t.key ? 'page' : undefined"
          class="flex shrink-0 items-center gap-2.5 rounded-xl px-3 py-2.5 text-sm font-medium whitespace-nowrap"
          :class="active.key === t.key ? 'bg-accent text-accent-foreground' : 'text-muted-foreground hover:bg-muted hover:text-foreground'">
          <component :is="t.icon" class="size-4" aria-hidden="true" />{{ t.label }}
        </RouterLink>
      </nav>
      <div class="min-w-0"><component :is="active.component" :key="active.key" /></div>
    </div>
  </div>
</template>
