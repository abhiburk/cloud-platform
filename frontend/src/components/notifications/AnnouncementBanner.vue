<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { Info, OctagonAlert, Wrench, X } from 'lucide-vue-next'
import { computed, ref } from 'vue'

import { api } from '@/lib/api'
import { dateTimeText, timeText } from '@/lib/dates'
import { useAuth } from '@/stores/auth'

/**
 * Staff's announcements on every page (admin → Customers → Announcements): planned maintenance, incidents and news for
 * this organization, with when (in the person's time zone) and the details. Dismissed per announcement and version
 * (a change shows it again); an incident in progress stays.
 */
export interface Announcement {
  id: string
  version: number
  kind: 'maintenance' | 'incident' | 'info'
  kind_label: string
  title: string
  message: string
  starts_at: string
  ends_at: string
  in_progress: boolean
  dismissible: boolean
}

const auth = useAuth()
const organizationId = computed(() => auth.organization?.id ?? null)
const { data } = useQuery({
  queryKey: computed(() => ['announcements', organizationId.value]),
  queryFn: async () => (await api.get<{ data: Announcement[] }>(`/api/v1/organizations/${organizationId.value}/announcements`)).data.data,
  enabled: computed(() => organizationId.value !== null),
  refetchInterval: 5 * 60_000,
})

const key = (a: Announcement) => `announcement:${a.id}:${a.version}`
function remembered(): Set<string> {
  const keys = new Set<string>()
  try {
    for (let i = 0; i < localStorage.length; i++) {
      const k = localStorage.key(i)
      if (k?.startsWith('announcement:')) keys.add(k)
    }
  } catch {
    // Storage unavailable (private browsing): nothing remembered.
  }
  return keys
}
const dismissed = ref<Set<string>>(remembered())
const open = ref<string | null>(null)
const shown = computed(() => (data.value ?? []).filter((a) => !a.dismissible || !dismissed.value.has(key(a))))

function dismiss(a: Announcement): void {
  try {
    localStorage.setItem(key(a), '1')
  } catch {
    // Storage unavailable: dismissed for this visit only.
  }
  dismissed.value = new Set([...dismissed.value, key(a)])
}

const sameDay = (a: Announcement) => new Date(a.starts_at).toDateString() === new Date(a.ends_at).toDateString()
const when = (a: Announcement) => `${dateTimeText(a.starts_at)} – ${sameDay(a) ? timeText(a.ends_at) : dateTimeText(a.ends_at)}`
const tone = (a: Announcement) => a.kind === 'incident' ? 'border-destructive/40 bg-destructive/10 text-destructive'
  : a.kind === 'maintenance' ? 'border-amber-500/40 bg-amber-500/10 text-amber-900 dark:text-amber-200' : 'border-primary/30 bg-primary/5 text-foreground'
</script>

<template>
  <div v-for="a in shown" :key="a.id" role="status" :data-announcement="a.id" class="rounded-2xl border px-4 py-3 text-sm" :class="tone(a)">
    <div class="flex items-start gap-3">
      <component :is="a.kind === 'incident' ? OctagonAlert : a.kind === 'maintenance' ? Wrench : Info" class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
      <div class="min-w-0 flex-1">
        <p class="font-semibold">
          {{ a.in_progress && a.kind !== 'info' ? 'In progress: ' : '' }}{{ a.title }}
          <span class="font-normal opacity-80">· {{ a.kind_label }} · {{ when(a) }}</span>
        </p>
        <!-- Staff's text, sanitised by the server. -->
        <!-- eslint-disable-next-line vue/no-v-html -->
        <div v-if="open === a.id" class="announcement-message mt-2 space-y-2 text-foreground/90" v-html="a.message" />
        <button type="button" class="mt-1 text-xs font-semibold underline" @click="open = open === a.id ? null : a.id">{{ open === a.id ? 'Hide details' : 'Details' }}</button>
      </div>
      <button v-if="a.dismissible" type="button" class="rounded-md p-1 opacity-70 hover:opacity-100" aria-label="Dismiss" @click="dismiss(a)"><X class="size-4" /></button>
    </div>
  </div>
</template>
