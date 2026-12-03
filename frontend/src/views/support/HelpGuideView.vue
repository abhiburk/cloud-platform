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
    <RouterLink :to="guide ? { name: 'support.topic', params: { topic: guide.topic.slug } } : { name: 'support' }" class="text-sm font-semibold text-primary hover:underline">← {{ guide?.topic.name ?? 'Support' }}</RouterLink>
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

<style scoped>
.guide-body :deep(h1), .guide-body :deep(h2) { font-size: 1.15rem; font-weight: 700; margin: 1.4rem 0 0.5rem; }
.guide-body :deep(h3) { font-size: 1rem; font-weight: 700; margin: 1.2rem 0 0.4rem; }
.guide-body :deep(p) { margin: 0.6rem 0; line-height: 1.7; }
.guide-body :deep(ul), .guide-body :deep(ol) { margin: 0.6rem 0; padding-left: 1.4rem; line-height: 1.7; }
.guide-body :deep(ul) { list-style: disc; }
.guide-body :deep(ol) { list-style: decimal; }
.guide-body :deep(a) { color: var(--color-primary); text-decoration: underline; }
.guide-body :deep(code) { font-family: var(--font-mono, monospace); font-size: 0.875em; background: var(--color-muted); border-radius: 0.375rem; padding: 0.1rem 0.35rem; }
.guide-body :deep(pre) { background: var(--color-muted); border-radius: 0.75rem; padding: 0.9rem 1rem; overflow-x: auto; margin: 0.8rem 0; }
.guide-body :deep(pre code) { background: none; padding: 0; }
.guide-body :deep(blockquote) { border-left: 3px solid var(--color-border); padding-left: 0.9rem; color: var(--color-muted-foreground); margin: 0.8rem 0; }
</style>
