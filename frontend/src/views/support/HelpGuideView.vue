<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { computed } from 'vue'
import { RouterLink, useRoute } from 'vue-router'

import { Alert, AlertDescription } from '@/components/ui/alert'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { dateText } from '@/lib/dates'
import { helpApi } from '@/lib/help'

/** One help guide; its text is staff's Markdown rendered by the server with HTML stripped, so it is safe to show. */
const route = useRoute()
const slug = computed(() => String(route.params.guide))
const { data: guide, error } = useQuery({ queryKey: computed(() => ['help-guide', slug.value]), queryFn: () => helpApi.guide(slug.value) })
</script>

<template>
  <div class="flex flex-col gap-5">
    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!guide" class="h-80 rounded-[22px]" />
    <div v-else class="flex flex-wrap items-start gap-5">
      <article class="min-w-0 flex-[999_1_560px] rounded-[22px] border bg-card p-6 sm:p-8">
        <h1 class="text-[26px] font-bold">{{ guide.title }}</h1>
        <p class="mt-1 text-sm text-muted-foreground">Updated {{ dateText(guide.updated_at) }}</p>
        <!-- eslint-disable-next-line vue/no-v-html -- server-rendered Markdown with HTML stripped and unsafe links removed -->
        <div class="guide-body mt-5" v-html="guide.html" />
      </article>
      <aside class="flex min-w-0 flex-[1_1_280px] flex-col gap-4">
        <section class="flex flex-col gap-2 rounded-[22px] border bg-card p-5">
          <h2 class="text-[15px] font-bold">Still need help?</h2>
          <p class="text-sm text-muted-foreground">Our team will look into it with you.</p>
          <RouterLink :to="{ name: 'support.new', query: guide.ticket_category ? { category: guide.ticket_category } : {} }" class="self-start rounded-[10px] border border-primary px-4 py-2 text-sm font-semibold text-primary hover:bg-secondary">Open a ticket</RouterLink>
        </section>
        <section v-if="guide.related.length" class="flex flex-col gap-2 rounded-[22px] border bg-card p-5">
          <h2 class="text-[15px] font-bold">More on {{ guide.topic.name }}</h2>
          <RouterLink v-for="r in guide.related" :key="r.slug" :to="{ name: 'support.guide', params: { guide: r.slug } }" class="text-sm text-primary hover:underline">{{ r.title }}</RouterLink>
        </section>
      </aside>
    </div>
  </div>
</template>
