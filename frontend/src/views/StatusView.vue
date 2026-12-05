<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { CheckCircle2, Info, OctagonAlert, TriangleAlert, Wrench } from 'lucide-vue-next'
import { computed, watchEffect } from 'vue'

import BrandMark from '@/components/brand/BrandMark.vue'
import { api } from '@/lib/api'
import { flagOf } from '@/lib/countries'
import { dateTimeText, sinceText, timeText } from '@/lib/dates'
import { useSite } from '@/stores/site'

/**
 * The public status page (no sign-in): the state of every region, incidents and maintenance under way, what is
 * planned, and the last 14 days. Refreshes every minute.
 */
type State = 'operational' | 'maintenance' | 'degraded' | 'incident'
interface Notice { id: string; kind: 'maintenance' | 'incident' | 'info'; kind_label: string; title: string; message: string; starts_at: string; ends_at: string; regions: string[] }
export interface Status {
  state: State
  text: string
  regions: { code: string; name: string; location: string | null; country_code: string | null; state: State; text: string }[]
  current: Notice[]
  upcoming: Notice[]
  recent: Notice[]
  updated_at: string
}

const site = useSite()
const { data, isError } = useQuery({
  queryKey: ['status'],
  queryFn: async () => (await api.get<{ data: Status }>('/api/v1/status')).data.data,
  refetchInterval: 60_000,
})
watchEffect(() => { document.title = `Service status · ${site.brand.name}` })

const tone: Record<State, string> = {
  operational: 'border-emerald-500/30 bg-emerald-500/10 text-emerald-800 dark:text-emerald-300',
  maintenance: 'border-amber-500/40 bg-amber-500/10 text-amber-900 dark:text-amber-200',
  degraded: 'border-amber-500/40 bg-amber-500/10 text-amber-900 dark:text-amber-200',
  incident: 'border-destructive/40 bg-destructive/10 text-destructive',
}
const icon = (s: State) => (s === 'operational' ? CheckCircle2 : s === 'maintenance' ? Wrench : s === 'incident' ? OctagonAlert : TriangleAlert)
const label: Record<State, string> = { operational: 'Operational', maintenance: 'Maintenance', degraded: 'Degraded', incident: 'Incident' }
const sameDay = (n: Notice) => new Date(n.starts_at).toDateString() === new Date(n.ends_at).toDateString()
const when = (n: Notice) => `${dateTimeText(n.starts_at)} – ${sameDay(n) ? timeText(n.ends_at) : dateTimeText(n.ends_at)}`
const sections = computed(() => [
  { title: 'Under way', items: data.value?.current ?? [] },
  { title: 'Planned', items: data.value?.upcoming ?? [] },
  { title: 'Past 14 days', items: data.value?.recent ?? [] },
].filter((s) => s.items.length))
</script>

<template>
  <div class="min-h-svh bg-background">
    <header class="border-b bg-card">
      <div class="mx-auto flex h-16 max-w-3xl items-center justify-between px-6">
        <RouterLink to="/" aria-label="Home"><BrandMark show-name /></RouterLink>
        <span class="text-sm text-muted-foreground">Service status</span>
      </div>
    </header>
    <main class="mx-auto flex max-w-3xl flex-col gap-6 px-6 py-10">
      <p v-if="isError" class="text-muted-foreground">The status can't be loaded right now. Please try again in a minute.</p>
      <template v-else-if="data">
        <section role="status" data-testid="overall" class="flex items-center gap-3 rounded-2xl border px-5 py-4 text-lg font-semibold" :class="tone[data.state]">
          <component :is="icon(data.state)" class="size-6 shrink-0" aria-hidden="true" />{{ data.text }}
          <span class="ml-auto text-xs font-normal opacity-80">Updated {{ sinceText(data.updated_at) }}</span>
        </section>

        <section v-if="data.regions.length" class="overflow-hidden rounded-2xl border bg-card">
          <h2 class="border-b px-5 py-3 text-sm font-semibold">Regions</h2>
          <ul class="divide-y">
            <li v-for="r in data.regions" :key="r.code" :data-region="r.code" class="flex items-center gap-3 px-5 py-3 text-sm">
              <span v-if="r.country_code" aria-hidden="true">{{ flagOf(r.country_code) }}</span>
              <span class="min-w-0 flex-1"><span class="font-medium">{{ r.name }}</span><span v-if="r.location" class="text-muted-foreground"> · {{ r.location }}</span>
                <span v-if="r.state !== 'operational'" class="block text-[12.5px] text-muted-foreground">{{ r.text }}</span></span>
              <span class="rounded-full border px-2.5 py-0.5 text-xs font-semibold" :class="tone[r.state]">{{ label[r.state] }}</span>
            </li>
          </ul>
        </section>

        <section v-for="s in sections" :key="s.title" class="flex flex-col gap-3">
          <h2 class="text-sm font-semibold">{{ s.title }}</h2>
          <article v-for="n in s.items" :key="n.id" :data-notice="n.id" class="rounded-2xl border bg-card px-5 py-4 text-sm">
            <p class="flex items-start gap-2 font-semibold">
              <component :is="n.kind === 'incident' ? OctagonAlert : n.kind === 'maintenance' ? Wrench : Info" class="mt-0.5 size-4 shrink-0" aria-hidden="true" />{{ n.title }}
            </p>
            <p class="mt-1 text-[13px] text-muted-foreground">{{ n.kind_label }} · {{ when(n) }}<template v-if="n.regions.length"> · {{ n.regions.join(', ') }}</template></p>
            <!-- Staff's text, sanitised by the server. -->
            <!-- eslint-disable-next-line vue/no-v-html -->
            <div class="announcement-message mt-2 space-y-2" v-html="n.message" />
          </article>
        </section>
        <p v-if="!sections.length" class="text-center text-sm text-muted-foreground">No incidents or maintenance in the past 14 days.</p>
      </template>
      <p v-else class="text-muted-foreground">Loading…</p>
    </main>
  </div>
</template>
