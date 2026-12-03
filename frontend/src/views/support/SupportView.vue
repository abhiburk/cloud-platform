<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { refDebounced } from '@vueuse/core'
import { ChevronLeft, Search } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'

import FilterTabs from '@/components/compute/FilterTabs.vue'
import TicketConversation from '@/components/support/TicketConversation.vue'
import { Skeleton } from '@/components/ui/skeleton'
import { dateTimeText } from '@/lib/dates'
import { marketplaceApi } from '@/lib/marketplace'
import { statusClass, statusText, supportApi, type TicketStatus } from '@/lib/support'
import { useAuth } from '@/stores/auth'

/**
 * Support (design B with C's help panel): a "How can we help?" panel with your plan and New ticket, then your tickets:
 * the list on the left, the chosen conversation on the right. On a phone, the list or the conversation.
 */
const auth = useAuth()
const route = useRoute()
const router = useRouter()
const org = computed(() => auth.organization!.id)
const search = ref('')
const q = refDebounced(search, 300)
const filter = ref<'active' | TicketStatus>('active')
const { data, isLoading } = useQuery({ queryKey: computed(() => ['support-tickets', org.value, filter.value, q.value]), queryFn: () => supportApi.tickets(org.value, filter.value, q.value), refetchInterval: 60_000 })
const tickets = computed(() => data.value?.data ?? [])
const counts = computed(() => data.value?.counts ?? { open: 0, waiting_on_customer: 0, resolved: 0 })
const filters = computed(() => [
  { value: 'active' as const, label: 'Open', count: counts.value.open + counts.value.waiting_on_customer },
  { value: 'waiting_on_customer' as const, label: 'Waiting on you', count: counts.value.waiting_on_customer },
  { value: 'resolved' as const, label: 'Resolved', count: counts.value.resolved },
])
const selected = computed(() => (typeof route.params.ticket === 'string' ? route.params.ticket : null))
// Wide screens open the newest ticket at once; phones show the list until one is chosen.
watch(tickets, (list) => {
  if (!selected.value && list[0] && window.matchMedia('(min-width: 1024px)').matches) router.replace({ name: 'support.ticket', params: { ticket: list[0].id } })
})
// The plan the organization pays for (a support service), shown in the panel.
const { data: services } = useQuery({ queryKey: computed(() => ['services', org.value]), queryFn: () => marketplaceApi.services(org.value), enabled: computed(() => auth.can('billing.view')) })
const plan = computed(() => services.value?.find((s) => s.group === 'support' && s.status === 'active')?.name ?? null)
</script>

<template>
  <div class="flex flex-col gap-5">
    <section class="flex flex-col items-center gap-4 rounded-3xl bg-sidebar px-6 py-8 text-center text-sidebar-foreground sm:px-8">
      <h1 class="text-[28px] font-bold text-white">How can we help?</h1>
      <label class="flex h-[52px] w-full max-w-[620px] items-center gap-2.5 rounded-2xl bg-card px-4 text-foreground">
        <Search class="size-[18px] text-muted-foreground" aria-hidden="true" />
        <input v-model="search" type="search" placeholder="Search your tickets" aria-label="Search your tickets" class="flex-1 bg-transparent text-[15px] outline-none" />
      </label>
      <div class="flex flex-wrap items-center justify-center gap-3">
        <span class="text-sm">{{ plan ?? 'Standard support' }}<template v-if="!plan"> · <RouterLink :to="{ name: 'marketplace', query: { tab: 'services' } }" class="font-semibold text-white underline">faster answers with a support plan</RouterLink></template></span>
        <RouterLink :to="{ name: 'support.new' }" class="rounded-[10px] bg-card px-4 py-2.5 text-sm font-semibold text-foreground hover:bg-muted">New ticket</RouterLink>
      </div>
    </section>

    <h2 class="mt-1 text-lg font-bold">Your tickets</h2>
    <div class="flex flex-wrap items-stretch gap-4">
      <aside aria-label="Tickets" class="min-w-0 flex-[1_1_320px] flex-col overflow-hidden rounded-[22px] border bg-card lg:max-w-[400px]" :class="selected ? 'hidden lg:flex' : 'flex'">
        <div class="border-b p-3.5"><FilterTabs v-model="filter" :options="filters" label="Status" class="flex-wrap" /></div>
        <Skeleton v-if="isLoading" class="m-4 h-40 rounded-xl" />
        <p v-else-if="!tickets.length" class="p-6 text-center text-sm text-muted-foreground">{{ search ? 'No ticket matches your search.' : filter === 'resolved' ? 'Nothing resolved yet.' : 'No open tickets. Need a hand? Open a new one.' }}</p>
        <RouterLink v-for="t in tickets" :key="t.id" :to="{ name: 'support.ticket', params: { ticket: t.id } }"
          class="flex flex-col gap-1.5 border-b px-4 py-3.5 last:border-b-0 hover:bg-muted/40" :class="selected === t.id ? 'bg-secondary/60 shadow-[inset_3px_0_0_var(--color-primary)]' : ''">
          <span class="flex justify-between gap-2"><span class="font-semibold">{{ t.subject }}</span><span class="shrink-0 text-[12px] text-muted-foreground">{{ dateTimeText(t.last_message_at) }}</span></span>
          <span v-if="t.preview" class="truncate text-[13px] text-muted-foreground">{{ t.preview }}</span>
          <span class="flex items-center gap-1.5"><span class="rounded-full px-2 py-0.5 text-[12px] font-semibold" :class="statusClass[t.status]">{{ statusText[t.status] }}</span><span class="font-mono text-[12px] text-muted-foreground">{{ t.number }}</span></span>
        </RouterLink>
      </aside>
      <div class="min-w-0 flex-[999_1_520px] flex-col gap-3" :class="selected ? 'flex' : 'hidden lg:flex'">
        <RouterLink v-if="selected" :to="{ name: 'support' }" class="inline-flex items-center gap-1 text-sm font-semibold text-primary lg:hidden"><ChevronLeft class="size-4" aria-hidden="true" />All tickets</RouterLink>
        <TicketConversation v-if="selected" :key="selected" :org="org" :id="selected" />
        <section v-else class="flex flex-1 items-center justify-center rounded-[22px] border bg-card p-10 text-center text-muted-foreground">Choose a ticket to see its conversation.</section>
      </div>
    </div>
  </div>
</template>
