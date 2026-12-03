<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { computed } from 'vue'
import { RouterLink, useRoute } from 'vue-router'

import AppTile from '@/components/marketplace/AppTile.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { marketplaceApi, withoutMachine } from '@/lib/marketplace'
import { useAuth } from '@/stores/auth'

/** One marketplace app: what it is, what to do once it is installed, what it needs and the ports it uses. */
const auth = useAuth()
const route = useRoute()
const slug = computed(() => String(route.params.app))
const { data: app, error } = useQuery({ queryKey: computed(() => ['marketplace-app', auth.organization?.id, slug.value]), queryFn: () => marketplaceApi.app(auth.organization!.id, slug.value) })
const needs = computed(() => {
  const a = app.value
  if (!a) return []
  const r = a.requirements
  return [
    { label: a.images.length > 1 ? 'Images' : 'Image', value: a.images.join(', ') },
    ...(r.vcpus ? [{ label: 'vCPUs', value: `at least ${r.vcpus}` }] : []),
    ...(r.memory_mb ? [{ label: 'Memory', value: `at least ${Math.round((r.memory_mb / 1024) * 10) / 10} GB` }] : []),
    ...(r.disk_gb ? [{ label: 'Boot disk', value: `at least ${r.disk_gb} GB` }] : []),
    { label: 'Public IPv4', value: r.public_ip ? 'needed' : 'optional' },
    ...(a.install_minutes ? [{ label: 'Install time', value: `about ${a.install_minutes} minutes` }] : []),
    { label: 'Price', value: 'the machine only' },
  ]
})
const steps = computed(() => (app.value?.after_install ? withoutMachine(app.value.after_install).split('\n').map((l) => l.trim()).filter(Boolean) : []))
</script>

<template>
  <div class="flex flex-col gap-5">
    <RouterLink :to="{ name: 'marketplace' }" class="text-sm font-semibold text-primary hover:underline">← Marketplace</RouterLink>
    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!app" class="h-64 rounded-[22px]" />
    <template v-else>
      <section class="flex flex-wrap items-center gap-4 rounded-[22px] border bg-card p-6">
        <AppTile :name="app.name" :logo="app.logo_url" size="lg" />
        <div class="min-w-0 flex-[1_1_320px]">
          <h1 class="text-[26px] font-bold">{{ app.name }}</h1>
          <p class="mt-1 text-muted-foreground">{{ app.category_name }} · {{ app.summary }}</p>
        </div>
        <RouterLink :to="{ name: 'virtual-machines.create', query: { app: app.slug } }" class="rounded-[10px] bg-primary px-4 py-3 text-[15px] font-semibold text-primary-foreground hover:bg-primary/90">Create a machine with it</RouterLink>
      </section>
      <div class="flex flex-wrap items-start gap-5">
        <section class="flex min-w-0 flex-[999_1_520px] flex-col gap-3.5 rounded-[22px] border bg-card p-6">
          <h2 class="text-[17px] font-bold">About</h2>
          <p class="leading-relaxed whitespace-pre-line text-foreground/80">{{ app.description || app.summary }}</p>
          <template v-if="steps.length">
            <h2 class="mt-2 text-[17px] font-bold">Once it is installed</h2>
            <ol class="list-decimal pl-5 text-[14.5px] leading-7 text-foreground/80"><li v-for="(s, i) in steps" :key="i">{{ s }}</li></ol>
          </template>
          <p class="text-[13px] text-muted-foreground">We install it and step away: updates and any licence it needs are yours, as on any machine.</p>
        </section>
        <aside class="flex min-w-0 flex-[1_1_280px] flex-col gap-4">
          <section class="flex flex-col gap-2.5 rounded-[22px] border bg-card p-5">
            <h2 class="text-[15px] font-bold">Needs</h2>
            <div v-for="n in needs" :key="n.label" class="flex justify-between gap-3 text-sm"><span class="text-muted-foreground">{{ n.label }}</span><span class="text-right font-semibold">{{ n.value }}</span></div>
          </section>
          <section v-if="app.ports.length" class="flex flex-col gap-2.5 rounded-[22px] border bg-card p-5">
            <h2 class="text-[15px] font-bold">Ports it uses</h2>
            <div v-for="p in app.ports" :key="`${p.port}/${p.protocol}`" class="flex justify-between gap-3 text-sm"><span class="font-mono">{{ p.port }}/{{ p.protocol }}</span><span class="text-muted-foreground">{{ p.purpose }}</span></div>
          </section>
        </aside>
      </div>
    </template>
  </div>
</template>
