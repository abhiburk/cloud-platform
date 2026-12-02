<script setup lang="ts">
import { Building2, DoorClosed } from 'lucide-vue-next'
import { computed } from 'vue'
import { RouterLink, useRoute } from 'vue-router'

import CloseOrganizationTab from '@/components/organization/CloseOrganizationTab.vue'
import GeneralTab from '@/components/organization/GeneralTab.vue'

/** The organization's settings, as tabs like Account settings (/organization/settings/<tab>): General, Close organization. */
const tabs = [
  { key: 'general', label: 'General', icon: Building2, component: GeneralTab },
  { key: 'close', label: 'Close organization', icon: DoorClosed, component: CloseOrganizationTab },
] as const
const route = useRoute()
const active = computed(() => tabs.find((t) => t.key === route.params.tab) ?? tabs[0])
</script>

<template>
  <div class="flex flex-col gap-6">
    <div>
      <h1 class="text-[26px] font-bold tracking-tight">Organization settings</h1>
      <p class="mt-1 text-muted-foreground">Its name, and closing it. The team, projects and billing profile have their own pages.</p>
    </div>
    <div class="grid items-start gap-6 md:grid-cols-[220px_minmax(0,1fr)]">
      <nav aria-label="Organization settings" class="-mx-1 flex gap-1 overflow-x-auto px-1 pb-1 md:sticky md:top-6 md:flex-col md:overflow-visible md:pb-0">
        <RouterLink v-for="t in tabs" :key="t.key" :to="{ name: 'organization-settings', params: { tab: t.key === 'general' ? undefined : t.key } }" :aria-current="active.key === t.key ? 'page' : undefined"
          class="flex shrink-0 items-center gap-2.5 rounded-xl px-3 py-2.5 text-sm font-medium whitespace-nowrap"
          :class="active.key === t.key ? 'bg-accent text-accent-foreground' : 'text-muted-foreground hover:bg-muted hover:text-foreground'">
          <component :is="t.icon" class="size-4" aria-hidden="true" />{{ t.label }}
        </RouterLink>
      </nav>
      <div class="min-w-0"><component :is="active.component" :key="active.key" /></div>
    </div>
  </div>
</template>
