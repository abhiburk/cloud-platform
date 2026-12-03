<script setup lang="ts">
import type { Component } from 'vue'
import { MessageCircleQuestion } from 'lucide-vue-next'
import { RouterLink, type RouteLocationRaw } from 'vue-router'

import { Button } from '@/components/ui/button'

/**
 * "Not available yet" for something the provider doesn't offer (yet): what it is, what to use meanwhile, and a way to
 * ask the team for it (a ticket with the subject filled in). One look on every create page.
 */
defineProps<{
  icon: Component
  title: string
  description: string
  /** The support ticket's category and subject when the customer asks for it. */
  ask: { category: 'machines' | 'network' | 'storage' | 'billing' | 'account' | 'other'; subject: string }
  /** Something to use meanwhile, e.g. private networks instead of VPCs. */
  alternative?: { label: string; to: RouteLocationRaw }
}>()
</script>

<template>
  <section class="flex flex-col items-center gap-4 rounded-[22px] border bg-card px-6 py-12 text-center">
    <span class="relative flex size-14 items-center justify-center rounded-2xl bg-secondary text-primary">
      <component :is="icon" class="size-7" aria-hidden="true" />
      <span class="absolute -right-1.5 -bottom-1.5 flex size-6 items-center justify-center rounded-full border-2 border-card bg-muted text-[11px] font-bold text-muted-foreground" aria-hidden="true">…</span>
    </span>
    <div class="flex max-w-lg flex-col gap-1.5">
      <h2 class="text-lg font-bold">{{ title }}</h2>
      <p class="text-sm text-muted-foreground">{{ description }}</p>
    </div>
    <div class="flex flex-wrap justify-center gap-2">
      <Button v-if="alternative" as-child><RouterLink :to="alternative.to">{{ alternative.label }}</RouterLink></Button>
      <Button :variant="alternative ? 'outline' : 'default'" as-child>
        <RouterLink :to="{ name: 'support.new', query: { category: ask.category, subject: ask.subject } }"><MessageCircleQuestion class="size-4" aria-hidden="true" />Ask our team</RouterLink>
      </Button>
    </div>
  </section>
</template>
