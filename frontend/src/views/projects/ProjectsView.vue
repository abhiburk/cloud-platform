<script setup lang="ts">
import PageHeader from '@/components/layout/PageHeader.vue'
import { Check, HardDrive, Network as NetworkIcon, Plus, Server } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { RouterLink } from 'vue-router'

import SearchBox from '@/components/compute/SearchBox.vue'
import ProjectActions from '@/components/projects/ProjectActions.vue'
import ProjectIcon from '@/components/projects/ProjectIcon.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { useSpend } from '@/lib/billing'
import { formatMoney } from '@/lib/onboarding'
import { matches } from '@/lib/search'
import { PROJECT_PURPOSES, useProjects } from '@/lib/projects'
import { useAuth } from '@/stores/auth'

/** The organization's projects: what each holds and what it has cost since the last invoice. */
const auth = useAuth()
const org = computed(() => auth.organization?.id)
const { projects, currentId, error, isPending, choose } = useProjects(org)
const { data: spend } = useSpend(org, computed(() => auth.can('billing.view')))
const search = ref('')
const shown = computed(() => (projects.value ?? []).filter((p) => matches(search.value, p.name, p.description, p.purpose)))
const spent = (id: string) => spend.value?.projects.find((p) => p.id === id)?.amount
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Projects">
      <template #description><span>Group machines, volumes and networks, e.g. per product or environment. One invoice covers them all.</span></template>
      <template #actions>
        <Button v-if="auth.can('resources.manage')" as-child class="h-10 px-3 sm:h-11 sm:px-5"><RouterLink :to="{ name: 'projects.create' }"><Plus class="size-4" aria-hidden="true" /><span class="hidden sm:inline">New project</span><span class="sm:hidden">New</span></RouterLink></Button>
      </template>
    </PageHeader>
    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <div v-else-if="isPending" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3"><Skeleton v-for="i in 3" :key="i" class="h-44 rounded-[22px]" /></div>
    <SearchBox v-if="!isPending && !error && (projects?.length ?? 0) > 3" v-model="search" label="Search projects" class="md:ml-auto" />
    <p v-if="search && !shown.length" class="text-muted-foreground">Nothing matches your search.</p>
    <div v-else-if="!isPending && !error" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
      <!-- Same shape whatever the description: it is clamped to two lines in a fixed space; the counts and footer sit at the bottom. -->
      <!-- Who it is (top), what it holds (one quiet line), what it costs and whether you work in it (footer band).
           Same shape whatever the description: it is clamped, and the rest sits at the bottom. -->
      <article v-for="p in shown" :key="p.id" class="relative flex h-full min-w-0 flex-col overflow-hidden rounded-[22px] border bg-card transition-colors hover:border-primary/40" :class="p.id === currentId ? 'border-primary/60' : ''">
        <div class="flex flex-1 flex-col gap-3 p-5">
          <div class="flex items-start gap-3">
            <ProjectIcon :icon="p.icon" :color="p.color" :image="p.icon_url" />
            <div class="min-w-0 flex-1">
              <div class="flex min-w-0 items-center gap-2">
                <RouterLink :to="{ name: 'projects.show', params: { project: p.id } }" class="truncate text-[15px] font-semibold after:absolute after:inset-0 after:rounded-[22px]">{{ p.name }}</RouterLink>
                <span v-if="p.purpose" class="shrink-0 rounded-full bg-secondary px-2 py-0.5 text-[11px] font-semibold text-secondary-foreground">{{ PROJECT_PURPOSES[p.purpose]?.label }}</span>
              </div>
              <p class="mt-0.5 line-clamp-2 h-10 text-[13px] leading-5 break-words text-muted-foreground" :title="p.description ?? undefined">{{ p.description ?? (p.is_default ? 'Made with your organization.' : 'No description.') }}</p>
            </div>
            <ProjectActions :project="p" />
          </div>
          <ul class="mt-auto flex flex-wrap gap-x-4 gap-y-1 text-[13px] text-muted-foreground" aria-label="Resources">
            <li class="flex items-center gap-1.5"><Server class="size-3.5" aria-hidden="true" /><span class="font-mono font-semibold text-foreground">{{ p.resources.machines }}</span>{{ p.resources.machines === 1 ? 'machine' : 'machines' }}</li>
            <li class="flex items-center gap-1.5"><HardDrive class="size-3.5" aria-hidden="true" /><span class="font-mono font-semibold text-foreground">{{ p.resources.volumes }}</span>{{ p.resources.volumes === 1 ? 'volume' : 'volumes' }}</li>
            <li class="flex items-center gap-1.5"><NetworkIcon class="size-3.5" aria-hidden="true" /><span class="font-mono font-semibold text-foreground">{{ p.resources.networks }}</span>{{ p.resources.networks === 1 ? 'network' : 'networks' }}</li>
          </ul>
        </div>
        <div class="flex items-center gap-3 border-t bg-muted/50 px-5 py-3">
          <div class="min-w-0 flex-1">
            <p class="text-[11px] text-muted-foreground">Spend since last invoice</p>
            <p class="truncate font-mono text-[15px] font-semibold">{{ spent(p.id) ? formatMoney(spent(p.id)!.amount, spent(p.id)!.currency) : formatMoney('0.00', spend?.currency ?? 'INR') }}</p>
          </div>
          <span v-if="p.id === currentId" class="flex shrink-0 items-center gap-1 rounded-full bg-success px-2.5 py-1 text-[12px] font-semibold text-success-foreground"><Check class="size-3.5" aria-hidden="true" />Current</span>
          <Button v-else variant="outline" size="sm" class="relative z-10 shrink-0" @click="choose(p.id)">Switch</Button>
        </div>
      </article>
    </div>
  </div>
</template>
