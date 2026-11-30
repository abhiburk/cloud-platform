<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { computed, watchEffect } from 'vue'
import { useRoute } from 'vue-router'

import BrandMark from '@/components/brand/BrandMark.vue'
import { api } from '@/lib/api'
import { useSite } from '@/stores/site'

interface LegalDocument { title: string; version: string; effective_at: string; content_html: string | null; external_url: string | null }

const route = useRoute()
const site = useSite()
const slug = computed(() => String(route.params.slug))
const { data, isPending, isError } = useQuery({
  queryKey: ['legal', slug],
  queryFn: async () => (await api.get<{ data: LegalDocument }>(`/api/v1/legal/${slug.value}`)).data.data,
  retry: false,
})
// Hosted on the operator's own site: go there.
watchEffect(() => {
  if (data.value?.external_url) window.location.replace(data.value.external_url)
})
watchEffect(() => {
  if (data.value) document.title = `${data.value.title} · ${site.brand.name}`
})
const effective = computed(() => (data.value ? new Date(data.value.effective_at).toLocaleDateString(undefined, { day: 'numeric', month: 'long', year: 'numeric' }) : ''))
</script>

<template>
  <div class="min-h-svh bg-background">
    <header class="border-b bg-card">
      <div class="mx-auto flex h-16 max-w-3xl items-center px-6">
        <RouterLink to="/" aria-label="Home"><BrandMark show-name /></RouterLink>
      </div>
    </header>
    <main class="mx-auto max-w-3xl px-6 py-10">
      <p v-if="isPending" class="text-muted-foreground">Loading…</p>
      <div v-else-if="isError" class="flex flex-col gap-2">
        <h1 class="text-2xl font-bold">This document isn't published</h1>
        <p class="text-muted-foreground">It may not be available yet. Please check back later.</p>
      </div>
      <article v-else-if="data && data.content_html">
        <h1 class="text-3xl font-bold">{{ data.title }}</h1>
        <p class="mt-2 text-sm text-muted-foreground">Version <span class="font-mono">{{ data.version }}</span> · in effect from {{ effective }}</p>
        <!-- Sanitised on the server (LegalDocument::safeContent). -->
        <div class="legal-content mt-8" v-html="data.content_html" />
      </article>
      <footer v-if="site.brand.company_legal_name || site.brand.company_address" class="mt-12 border-t pt-6 text-sm text-muted-foreground">
        {{ [site.brand.company_legal_name, site.brand.company_address].filter(Boolean).join(' · ') }}
      </footer>
    </main>
  </div>
</template>

<style scoped>
.legal-content {
  line-height: 1.7;
}
.legal-content :deep(h2) {
  margin: 2rem 0 0.75rem;
  font-size: 1.35rem;
  font-weight: 700;
}
.legal-content :deep(h3) {
  margin: 1.5rem 0 0.5rem;
  font-size: 1.1rem;
  font-weight: 600;
}
.legal-content :deep(p) {
  margin: 0 0 1rem;
}
.legal-content :deep(ul),
.legal-content :deep(ol) {
  margin: 0 0 1rem;
  padding-left: 1.5rem;
}
.legal-content :deep(ul) {
  list-style: disc;
}
.legal-content :deep(ol) {
  list-style: decimal;
}
.legal-content :deep(a) {
  color: var(--primary);
  text-decoration: underline;
}
.legal-content :deep(blockquote) {
  margin: 0 0 1rem;
  border-left: 3px solid var(--border);
  padding-left: 1rem;
  color: var(--muted-foreground);
}
</style>
