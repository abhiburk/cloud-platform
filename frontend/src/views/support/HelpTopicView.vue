<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { computed } from 'vue'
import { RouterLink, useRoute } from 'vue-router'

import { Skeleton } from '@/components/ui/skeleton'
import { helpApi } from '@/lib/help'

/** One help topic: its guides. */
const route = useRoute()
const slug = computed(() => String(route.params.topic))
const { data: topics } = useQuery({ queryKey: ['help-topics'], queryFn: helpApi.topics, staleTime: 5 * 60 * 1000 })
const topic = computed(() => topics.value?.find((t) => t.slug === slug.value))
const { data: guides, isLoading } = useQuery({ queryKey: computed(() => ['help-guides', 'topic', slug.value]), queryFn: () => helpApi.guides({ topic: slug.value, limit: 50 }) })
</script>

<template>
  <div class="flex flex-col gap-5">
    <RouterLink :to="{ name: 'support' }" class="text-sm font-semibold text-primary hover:underline">← Support</RouterLink>
    <div>
      <h1 class="text-[26px] font-bold">{{ topic?.name ?? 'Guides' }}</h1>
      <p v-if="topic?.description" class="mt-1 text-muted-foreground">{{ topic.description }}</p>
    </div>
    <Skeleton v-if="isLoading" class="h-48 rounded-[22px]" />
    <section v-else-if="!guides?.length" class="rounded-[22px] border bg-card p-10 text-center text-muted-foreground">No guides here yet.</section>
    <ul v-else class="flex flex-col divide-y rounded-[22px] border bg-card">
      <li v-for="g in guides" :key="g.slug">
        <RouterLink :to="{ name: 'support.guide', params: { guide: g.slug } }" class="flex flex-col gap-0.5 px-5 py-4 hover:bg-muted/40">
          <span class="font-semibold">{{ g.title }}</span><span class="text-sm text-muted-foreground">{{ g.summary }}</span>
        </RouterLink>
      </li>
    </ul>
    <p class="text-sm text-muted-foreground">Can't find it? <RouterLink :to="{ name: 'support.new' }" class="font-semibold text-primary hover:underline">Ask our team</RouterLink>.</p>
  </div>
</template>
