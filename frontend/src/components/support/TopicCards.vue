<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { RouterLink } from 'vue-router'

import { helpApi, topicInitials } from '@/lib/help'

/** The help topics as cards (only those with published guides). */
const { data: topics } = useQuery({ queryKey: ['help-topics'], queryFn: helpApi.topics, staleTime: 5 * 60 * 1000 })
</script>

<template>
  <nav v-if="topics?.length" aria-label="Help topics" class="grid gap-3 [grid-template-columns:repeat(auto-fill,minmax(220px,1fr))]">
    <RouterLink v-for="t in topics" :key="t.slug" :to="{ name: 'support.topic', params: { topic: t.slug } }" class="flex items-start gap-3 rounded-[18px] border bg-card p-4 hover:bg-muted/40">
      <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-secondary font-mono font-semibold text-primary" aria-hidden="true">{{ topicInitials(t.name) }}</span>
      <span class="min-w-0"><span class="block font-semibold">{{ t.name }}</span><span class="block text-[13px] text-muted-foreground">{{ t.count }} {{ t.count === 1 ? 'guide' : 'guides' }}</span></span>
    </RouterLink>
  </nav>
</template>
