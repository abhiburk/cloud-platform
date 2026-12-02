<script setup lang="ts">
import { hourNow, todayText } from '@/lib/dates'
import { useQuery } from '@tanstack/vue-query'
import { CheckCircle2, CreditCard, Server, Users, X } from 'lucide-vue-next'
import { computed } from 'vue'
import { RouterLink } from 'vue-router'
import { toast } from 'vue-sonner'

import BalanceCard from '@/components/billing/BalanceCard.vue'
import SpendCard from '@/components/billing/SpendCard.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import { Button } from '@/components/ui/button'
import { api, errorMessage } from '@/lib/api'
import { computeApi } from '@/lib/compute'
import { onboardingApi } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

const auth = useAuth()
const org = computed(() => auth.organization!)
const firstName = computed(() => auth.user?.name.split(' ')[0] ?? '')
const greeting = computed(() => {
  const hour = hourNow()
  return hour < 12 ? 'Good morning' : hour < 17 ? 'Good afternoon' : 'Good evening'
})

const { data: onboarding } = useQuery({ queryKey: computed(() => ['onboarding', org.value.id]), queryFn: () => onboardingApi.state(org.value.id) })
const ready = computed(() => onboarding.value?.ready_for_service === true)
const nextLabel = computed(() => ({
  billing_details: 'next: billing details', verification: 'next: verify your identity', verification_pending: 'identity check in review',
  add_funds: 'next: add funds', payment_method: 'next: save a card', approval: 'account in review', postpaid_rejected: 'next: choose prepaid',
  blocked: 'billing account on hold', checking: 'checking…', ready: 'ready',
} as Record<string, string>)[onboarding.value?.next ?? ''] ?? '')

// Balance comes from CloudBill (BalanceCard); spend and machines arrive with billing and compute. Nothing is invented.
const next = computed(() => [
  { icon: CreditCard, title: 'Set up billing', hint: 'Your billing profile, then a top-up or a saved card.', done: ready.value, to: '/onboarding' },
  { icon: Server, title: 'Create your first machine', hint: 'Ready in about a minute once billing is set.', done: (machines.value?.meta.total ?? 0) > 0, to: ready.value ? '/virtual-machines/create' : null },
  ...(auth.can('members.manage') ? [{ icon: Users, title: 'Invite your team', hint: 'Admins, billing and members.', done: false, to: '/team' }] : []),
])
const { data: machines } = useQuery({ queryKey: computed(() => ['machines', org.value.id, 'count']), queryFn: () => computeApi.machines(org.value.id, { per_page: 1 }) })
const doneCount = computed(() => next.value.filter((s) => s.done).length)

// Get started sits on top until the user closes it; closing it is remembered on their account (every device).
const showGettingStarted = computed(() => auth.user?.preferences?.hide_getting_started !== true)
async function hideGettingStarted(): Promise<void> {
  try {
    await api.patch('/api/v1/me', { preferences: { hide_getting_started: true } })
    await auth.fetchUser()
    toast('Get started is hidden', { description: 'Setup and your first machine are always in the menu.' })
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <div>
      <p class="text-[13px] text-muted-foreground">{{ todayText() }}</p>
      <h1 class="mt-1 text-[26px] font-bold tracking-tight">{{ greeting }}, {{ firstName }}</h1>
    </div>

    <section v-if="showGettingStarted" class="relative rounded-[22px] border bg-card p-6">
      <SectionHeader title="Get started" :hint="ready ? 'Your account is ready for service.' : 'A few steps to your first machine.'">
        <span class="flex items-center gap-2">
          <span class="rounded-full px-3 py-1.5 text-[13px] font-semibold whitespace-nowrap" :class="ready ? 'bg-success text-success-foreground' : 'bg-secondary text-secondary-foreground'">
            {{ ready ? '✓ Ready for service' : `${doneCount} of ${next.length} done` }}
          </span>
          <Button variant="ghost" size="icon" class="size-8" aria-label="Hide Get started for good" title="Hide for good" @click="hideGettingStarted"><X class="size-4" aria-hidden="true" /></Button>
        </span>
      </SectionHeader>
      <div class="mt-4 grid gap-3 md:grid-cols-3">
        <component :is="step.to && !step.done ? RouterLink : 'div'" v-for="step in next" :key="step.title" :to="step.to ?? undefined" class="flex items-start gap-3 rounded-2xl bg-muted p-4" :class="step.to && !step.done ? 'hover:bg-accent' : ''">
          <span class="flex size-10 shrink-0 items-center justify-center rounded-xl" :class="step.done ? 'bg-success text-success-foreground' : 'bg-secondary text-primary'">
            <CheckCircle2 v-if="step.done" class="size-5" aria-hidden="true" /><component :is="step.icon" v-else class="size-5" aria-hidden="true" />
          </span>
          <span>
            <span class="block text-sm font-semibold">{{ step.title }}</span>
            <span class="block text-[13px] text-muted-foreground">{{ step.hint }}</span>
          </span>
        </component>
      </div>
    </section>

    <section v-if="onboarding && !ready" class="flex flex-wrap items-center gap-4 rounded-[22px] border border-primary/25 bg-accent p-5">
      <div class="min-w-64 flex-1">
        <h2 class="text-[17px] font-bold">Finish setting up to launch machines</h2>
        <p class="mt-0.5 text-[13px] text-muted-foreground">{{ org.name }} · {{ nextLabel }}</p>
      </div>
      <Button as-child class="h-11 px-5"><RouterLink :to="{ name: 'onboarding' }">Continue setup</RouterLink></Button>
    </section>

    <BalanceCard v-if="onboarding?.set_up" />
    <SpendCard v-if="onboarding?.set_up" />

  </div>
</template>
