<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { Plus, Server } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { RouterLink } from 'vue-router'

import FilterTabs from '@/components/compute/FilterTabs.vue'
import MachineActions from '@/components/compute/MachineActions.vue'
import StatusBadge from '@/components/compute/StatusBadge.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { computeApi, cycleLabel, memory, type Machine } from '@/lib/compute'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/** The organization's machines as cards (the list style every resource uses); refreshes while one is changing. */
const auth = useAuth()
const org = computed(() => auth.organization!.id)
const { data, error } = useQuery({
  queryKey: computed(() => ['machines', org.value]),
  queryFn: () => computeApi.machines(org.value),
  refetchInterval: (q) => (q.state.data?.data.some((m) => m.busy) ? 3000 : false),
})
const gone = (m: Machine) => ['destroyed', 'failed'].includes(m.status)
const filters = { all: () => true, running: (m: Machine) => !gone(m) && m.status !== 'stopped', stopped: (m: Machine) => m.status === 'stopped', gone } as const
const filter = ref<keyof typeof filters>('all')
const list = computed(() => data.value?.data ?? [])
const shown = computed(() => list.value.filter(filters[filter.value]))
const tabs = computed(() => [
  { value: 'all' as const, label: 'All', count: list.value.length },
  { value: 'running' as const, label: 'Running', count: list.value.filter(filters.running).length },
  { value: 'stopped' as const, label: 'Stopped', count: list.value.filter(filters.stopped).length },
  { value: 'gone' as const, label: 'Destroyed', count: list.value.filter(gone).length },
])
</script>

<template>
  <div class="flex flex-col gap-6">
    <div class="flex flex-wrap items-end gap-3">
      <div class="mr-auto">
        <h1 class="text-[26px] font-bold tracking-tight">Virtual machines</h1>
        <p v-if="data" class="mt-1 text-muted-foreground">{{ data.limits.machines }} of {{ data.limits.max_machines }} machines · {{ data.limits.vcpus }} of {{ data.limits.max_vcpus }} vCPUs in use</p>
      </div>
      <Button v-if="auth.can('resources.manage')" as-child class="h-11 px-5"><RouterLink :to="{ name: 'virtual-machines.create' }"><Plus class="size-4" aria-hidden="true" />New virtual machine</RouterLink></Button>
    </div>

    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <div v-else-if="!data" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3"><Skeleton v-for="i in 3" :key="i" class="h-52 rounded-[22px]" /></div>

    <section v-else-if="!list.length" class="flex flex-col items-center gap-3 rounded-[22px] border bg-card p-10 text-center">
      <span class="flex size-12 items-center justify-center rounded-2xl bg-secondary text-primary"><Server class="size-6" aria-hidden="true" /></span>
      <h2 class="text-lg font-bold">No virtual machines yet</h2>
      <p class="max-w-md text-sm text-muted-foreground">Pick a region, an operating system and a size. Your machine is ready in about a minute.</p>
      <Button v-if="auth.can('resources.manage')" as-child class="mt-1 h-11"><RouterLink :to="{ name: 'virtual-machines.create' }">Create your first virtual machine</RouterLink></Button>
    </section>

    <template v-else>
      <FilterTabs v-model="filter" :options="tabs" label="Filter virtual machines" />
      <p v-if="!shown.length" class="text-muted-foreground">No machines with this status.</p>
      <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
        <article v-for="m in shown" :key="m.id" class="relative flex flex-col gap-4 rounded-[22px] border bg-card p-5 transition-colors hover:border-primary/40" :class="gone(m) ? 'opacity-70' : ''">
          <div class="flex items-start gap-3">
            <span class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-secondary font-mono text-sm font-bold text-primary">{{ m.image.name.slice(0, 2) }}</span>
            <div class="min-w-0 flex-1">
              <!-- The whole card opens the machine; the menu sits above the link. -->
              <RouterLink :to="{ name: 'virtual-machines.show', params: { virtualMachine: m.id } }" class="block truncate font-mono text-[15px] font-semibold after:absolute after:inset-0 after:rounded-[22px]">{{ m.name }}</RouterLink>
              <p class="truncate text-[13px] text-muted-foreground">{{ m.image.name }} · {{ m.region.name }}</p>
            </div>
            <StatusBadge :status="m.status" :busy="m.busy" />
            <MachineActions v-if="auth.can('resources.manage')" :org="org" :machine="m" variant="menu" />
          </div>
          <p class="font-mono text-sm" :class="m.public_ip ? '' : 'text-muted-foreground'">
            {{ m.status === 'destroyed' ? 'Destroyed' : m.status === 'failed' ? 'Not created' : (m.public_ip ?? m.private_ip ?? 'Address assigned when ready') }}
          </p>
          <div class="grid grid-cols-3 gap-2 rounded-2xl bg-muted p-3 text-center">
            <div><p class="text-[11px] text-muted-foreground uppercase">vCPU</p><p class="font-mono font-semibold">{{ m.size.cpu }}</p></div>
            <div><p class="text-[11px] text-muted-foreground uppercase">Memory</p><p class="font-mono font-semibold">{{ memory(m.size.memory_mb) }}</p></div>
            <div><p class="text-[11px] text-muted-foreground uppercase">Disk</p><p class="font-mono font-semibold">{{ m.size.disk_gb }} GB</p></div>
          </div>
          <p v-if="m.price" class="text-sm text-muted-foreground">
            <span class="font-mono font-semibold text-foreground">{{ formatMoney(m.price.amount.amount, m.price.amount.currency) }}</span>/{{ m.price.unit }} · {{ cycleLabel[m.billing_cycle] }}
          </p>
          <p v-else-if="m.failure_message" class="text-sm text-destructive">{{ m.failure_message }}</p>
        </article>
      </div>
    </template>
  </div>
</template>
