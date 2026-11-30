<script setup lang="ts">
import { CreditCard, Server, Users } from 'lucide-vue-next'
import { computed } from 'vue'

import SectionHeader from '@/components/layout/SectionHeader.vue'
import { useAuth } from '@/stores/auth'

const auth = useAuth()
const firstName = computed(() => auth.user?.name.split(' ')[0] ?? '')
const greeting = computed(() => {
  const hour = new Date().getHours()
  return hour < 12 ? 'Good morning' : hour < 17 ? 'Good afternoon' : 'Good evening'
})

// Real figures (balance, spend, machines) arrive with billing and compute; nothing here is invented.
const next = [
  { icon: CreditCard, title: 'Set up billing', hint: 'Billing details, then a top-up or a saved card.' },
  { icon: Server, title: 'Create your first machine', hint: 'Ready in about a minute once billing is set.' },
  { icon: Users, title: 'Invite your team', hint: 'Admins, billing and members.' },
]
</script>

<template>
  <div class="flex flex-col gap-6">
    <div>
      <p class="text-[13px] text-muted-foreground">{{ new Date().toLocaleDateString('en-IN', { weekday: 'long', day: 'numeric', month: 'long' }) }}</p>
      <h1 class="mt-1 text-[26px] font-bold tracking-tight">{{ greeting }}, {{ firstName }}</h1>
    </div>
    <section class="rounded-[22px] border bg-card p-6">
      <SectionHeader title="Get started" hint="Three steps to your first machine.">
        <span class="rounded-full bg-secondary px-3 py-1.5 text-[13px] font-semibold whitespace-nowrap text-secondary-foreground">0 of 3 done</span>
      </SectionHeader>
      <div class="mt-4 grid gap-3 md:grid-cols-3">
        <div v-for="step in next" :key="step.title" class="flex items-start gap-3 rounded-2xl bg-muted p-4">
          <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-secondary text-primary"><component :is="step.icon" class="size-5" aria-hidden="true" /></span>
          <span>
            <span class="block text-sm font-semibold">{{ step.title }}</span>
            <span class="block text-[13px] text-muted-foreground">{{ step.hint }}</span>
          </span>
        </div>
      </div>
    </section>
  </div>
</template>
