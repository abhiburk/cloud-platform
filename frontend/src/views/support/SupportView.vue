<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { refDebounced } from '@vueuse/core'
import { ChevronLeft, Search } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'

import FilterTabs from '@/components/compute/FilterTabs.vue'
import TicketConversation from '@/components/support/TicketConversation.vue'
import SectionTabs from '@/components/layout/SectionTabs.vue'
import TopicCards from '@/components/support/TopicCards.vue'
import { Skeleton } from '@/components/ui/skeleton'
import { dateTimeText } from '@/lib/dates'
import { helpApi } from '@/lib/help'
import { priorityText, statusClass, statusText, supportApi, type TicketStatus } from '@/lib/support'
import { useAuth } from '@/stores/auth'

/**
 * Support (design B with C's help panel): a "How can we help?" panel with your plan and New ticket, then your tickets:
 * the list on the left, the chosen conversation on the right. On a phone, the list or the conversation.
 */
const auth = useAuth()
const route = useRoute()
const router = useRouter()
const org = computed(() => auth.organization!.id)
// Two tabs (Help, Tickets): finding an answer and following up a ticket each get the whole page.
const tab = computed<'help' | 'tickets'>(() => (route.name === 'support' ? 'help' : 'tickets'))
const tabs = computed(() => [{ value: 'help' as const, label: 'Help' },
  { value: 'tickets' as const, label: counts.value.waiting_on_customer ? `Tickets · ${counts.value.waiting_on_customer} waiting on you` : 'Tickets' }])
const openTab = (t: 'help' | 'tickets') => router.push({ name: t === 'help' ? 'support' : 'support.tickets' })
const search = ref('')
const q = refDebounced(search, 300)
const ticketSearch = ref('')
const tq = refDebounced(ticketSearch, 300)
const filter = ref<'active' | TicketStatus>('active')
const { data, isLoading } = useQuery({ queryKey: computed(() => ['support-tickets', org.value, filter.value, tq.value]), queryFn: () => supportApi.tickets(org.value, filter.value, tq.value), refetchInterval: 60_000 })
const tickets = computed(() => data.value?.data ?? [])
// A few guides to start from (staff's order).
const { data: popular } = useQuery({ queryKey: ['help-guides', 'popular'], queryFn: () => helpApi.guides({ limit: 3 }), staleTime: 5 * 60 * 1000 })
const { data: guides } = useQuery({ queryKey: computed(() => ['help-guides', 'q', q.value]), queryFn: () => helpApi.guides({ q: q.value, limit: 6 }), enabled: computed(() => q.value.trim().length >= 2) })
const counts = computed(() => data.value?.counts ?? { open: 0, waiting_on_customer: 0, resolved: 0 })
const filters = computed(() => [
  { value: 'active' as const, label: 'Open', count: counts.value.open + counts.value.waiting_on_customer },
  { value: 'waiting_on_customer' as const, label: 'Waiting on you', count: counts.value.waiting_on_customer },
  { value: 'resolved' as const, label: 'Resolved', count: counts.value.resolved },
])
const selected = computed(() => (typeof route.params.ticket === 'string' ? route.params.ticket : null))
// Wide screens open the newest ticket at once; phones show the list until one is chosen.
watch([tickets, tab], ([list]) => {
  if (tab.value === 'tickets' && !selected.value && list[0] && window.matchMedia('(min-width: 1024px)').matches) router.replace({ name: 'support.ticket', params: { ticket: list[0].id } })
}, { immediate: true })
// The organization's support plan and how soon we answer (normal priority), shown in the panel.
const plan = computed(() => data.value?.plan ?? null)
</script>

<template>
  <div class="flex flex-col gap-5">
    <SectionTabs :model-value="tab" :options="tabs" label="Support" @update:model-value="openTab" />

    <template v-if="tab === 'help'">
    <RouterLink v-if="counts.waiting_on_customer" :to="{ name: 'support.tickets' }" class="flex items-center gap-3 rounded-[18px] bg-warning px-5 py-3.5 text-sm text-warning-foreground hover:opacity-90">
      <span class="flex-1"><strong>{{ counts.waiting_on_customer }} {{ counts.waiting_on_customer === 1 ? 'ticket is' : 'tickets are' }} waiting on your reply.</strong> Our team needs something from you to carry on.</span><span class="font-semibold">View</span>
    </RouterLink>
    <!-- Header B (canvas "Support header"): the search card, and the plan card beside it. -->
    <div class="flex flex-wrap items-stretch gap-4">
      <section class="flex min-w-0 flex-[999_1_520px] flex-col justify-center gap-3.5 rounded-[22px] border bg-card p-6">
        <h1 class="text-[26px] font-bold">How can we help?</h1>
        <label class="flex h-[50px] items-center gap-2.5 rounded-xl border bg-background px-3.5">
          <Search class="size-[18px] text-muted-foreground" aria-hidden="true" />
          <input v-model="search" type="search" placeholder="Search guides" aria-label="Search guides" class="flex-1 bg-transparent text-[15px] outline-none" />
        </label>
        <p v-if="popular?.length" class="text-[13.5px] text-muted-foreground">Popular:
          <template v-for="(g, i) in popular" :key="g.slug"><template v-if="i"> · </template><RouterLink :to="{ name: 'support.guide', params: { guide: g.slug } }" class="text-primary hover:underline">{{ g.title }}</RouterLink></template>
        </p>
      </section>
      <aside class="flex min-w-0 flex-[1_1_300px] flex-col gap-2.5 rounded-[22px] bg-sidebar p-6 text-sidebar-foreground">
        <p class="text-[13px] opacity-80">Your support plan</p>
        <p class="text-xl font-bold text-white">{{ plan?.name ?? 'Standard support' }}</p>
        <dl v-if="plan" class="grid grid-cols-[1fr_auto] gap-x-3 gap-y-1 text-[13.5px]">
          <template v-for="p in (['normal', 'high', 'urgent'] as const)" :key="p"><dt>{{ p === 'normal' ? 'Low and normal' : priorityText[p] }}</dt><dd class="text-right">{{ plan.answers[p] }}</dd></template>
        </dl>
        <RouterLink v-if="plan?.name === 'Standard support'" :to="{ name: 'marketplace', query: { tab: 'services' } }" class="text-[13px] font-semibold text-white underline">Faster answers with a support plan</RouterLink>
        <RouterLink :to="{ name: 'support.new' }" class="mt-auto self-start rounded-[10px] bg-card px-4 py-2.5 text-sm font-semibold text-foreground hover:bg-muted">New ticket</RouterLink>
      </aside>
    </div>

    <!-- Searching: matching guides first (piece 4); otherwise the topics. -->
    <section v-if="q.trim().length >= 2" aria-label="Guides" class="flex flex-col gap-2 rounded-[22px] border bg-card p-5">
      <h2 class="text-[15px] font-bold">Guides</h2>
      <p v-if="!guides?.length" class="text-sm text-muted-foreground">No guide matches "{{ q }}". <RouterLink :to="{ name: 'support.new' }" class="font-semibold text-primary hover:underline">Ask our team</RouterLink>.</p>
      <RouterLink v-for="g in guides ?? []" :key="g.slug" :to="{ name: 'support.guide', params: { guide: g.slug } }" class="flex flex-col rounded-xl px-3 py-2 hover:bg-muted/50">
        <span class="font-semibold text-primary">{{ g.title }}</span><span class="text-[13px] text-muted-foreground">{{ g.topic.name }} · {{ g.summary }}</span>
      </RouterLink>
    </section>
    <TopicCards v-else />
    </template>

    <template v-else>
    <!-- The same two columns as the list and the conversation below, so the search is exactly as wide as the list. -->
    <div class="flex flex-wrap items-center gap-4">
      <label class="flex h-10 min-w-0 flex-[1_1_320px] items-center gap-2 rounded-xl border bg-card px-3 lg:max-w-[400px]">
        <Search class="size-4 text-muted-foreground" aria-hidden="true" />
        <input v-model="ticketSearch" type="search" placeholder="Search by subject or number" aria-label="Search your tickets" class="flex-1 bg-transparent text-sm outline-none" />
      </label>
      <div class="flex min-w-0 flex-[999_1_520px] justify-end">
        <RouterLink :to="{ name: 'support.new' }" class="rounded-[10px] bg-primary px-4 py-2.5 text-sm font-semibold text-primary-foreground hover:bg-primary/90">New ticket</RouterLink>
      </div>
    </div>
    <div class="flex flex-wrap items-stretch gap-4">
      <aside aria-label="Tickets" class="min-w-0 flex-[1_1_320px] flex-col overflow-hidden rounded-[22px] border bg-card lg:max-w-[400px]" :class="selected ? 'hidden lg:flex' : 'flex'">
        <div class="border-b p-3.5"><FilterTabs v-model="filter" :options="filters" label="Status" class="flex-wrap" /></div>
        <Skeleton v-if="isLoading" class="m-4 h-40 rounded-xl" />
        <p v-else-if="!tickets.length" class="p-6 text-center text-sm text-muted-foreground">{{ ticketSearch ? 'No ticket matches your search.' : filter === 'resolved' ? 'Nothing resolved yet.' : 'No open tickets. Need a hand? Open a new one.' }}</p>
        <RouterLink v-for="t in tickets" :key="t.id" :to="{ name: 'support.ticket', params: { ticket: t.id } }"
          class="flex flex-col gap-1.5 border-b px-4 py-3.5 last:border-b-0 hover:bg-muted/40" :class="selected === t.id ? 'bg-secondary/60 shadow-[inset_3px_0_0_var(--color-primary)]' : ''">
          <span class="flex justify-between gap-2"><span class="font-semibold">{{ t.subject }}</span><span class="shrink-0 text-[12px] text-muted-foreground">{{ dateTimeText(t.last_message_at) }}</span></span>
          <span v-if="t.preview" class="truncate text-[13px] text-muted-foreground">{{ t.preview }}</span>
          <span class="flex items-center gap-1.5"><span class="rounded-full px-2 py-0.5 text-[12px] font-semibold" :class="statusClass[t.status]">{{ statusText[t.status] }}</span><span class="font-mono text-[12px] text-muted-foreground">{{ t.number }}</span></span>
        </RouterLink>
      </aside>
      <div class="min-w-0 flex-[999_1_520px] flex-col gap-3" :class="selected ? 'flex' : 'hidden lg:flex'">
        <RouterLink v-if="selected" :to="{ name: 'support.tickets' }" class="inline-flex items-center gap-1 text-sm font-semibold text-primary lg:hidden"><ChevronLeft class="size-4" aria-hidden="true" />All tickets</RouterLink>
        <TicketConversation v-if="selected" :key="selected" :org="org" :id="selected" />
        <section v-else class="flex flex-1 items-center justify-center rounded-[22px] border bg-card p-10 text-center text-muted-foreground">Choose a ticket to see its conversation.</section>
      </div>
    </div>
    </template>
  </div>
</template>
