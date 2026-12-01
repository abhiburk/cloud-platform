<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { Plus, Server } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { RouterLink } from 'vue-router'

import MachineStatusBadge from '@/components/compute/MachineStatusBadge.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { computeApi, memory, type MachineStatus } from '@/lib/compute'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/** The organization's machines as cards; refreshes every few seconds while one is changing. */
const auth = useAuth()
const org = computed(() => auth.organization!.id)
const { data, error } = useQuery({
  queryKey: computed(() => ['machines', org.value]),
  queryFn: () => computeApi.machines(org.value),
  refetchInterval: (q) => (q.state.data?.data.some((m) => m.busy) ? 3000 : false),
})
const filter = ref<'all' | 'running' | 'stopped'>('all')
const shown = computed(() => (data.value?.data ?? []).filter((m) => filter.value === 'all' || (filter.value === 'running' ? !['stopped', 'destroyed', 'failed'].includes(m.status) : ['stopped', 'destroyed', 'failed'].includes(m.status as MachineStatus))))
const live = computed(() => (data.value?.data ?? []).filter((m) => !['destroyed', 'failed'].includes(m.status)))
</script>

<template>
  <div class="flex flex-col gap-6">
    <div class="flex flex-wrap items-end gap-3">
      <div class="mr-auto">
        <h1 class="text-[26px] font-bold tracking-tight">Machines</h1>
        <p v-if="data" class="mt-1 text-muted-foreground">
          {{ live.length }} of {{ data.limits.max_machines }} machines · {{ data.limits.vcpus }} of {{ data.limits.max_vcpus }} vCPUs in use
        </p>
      </div>
      <Button v-if="auth.can('resources.manage')" as-child class="h-11 px-5"><RouterLink :to="{ name: 'machine-create' }"><Plus class="size-4" aria-hidden="true" />New machine</RouterLink></Button>
    </div>

    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <div v-else-if="!data" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3"><Skeleton v-for="i in 3" :key="i" class="h-48 rounded-[22px]" /></div>

    <section v-else-if="!data.data.length" class="flex flex-col items-center gap-3 rounded-[22px] border bg-card p-10 text-center">
      <span class="flex size-12 items-center justify-center rounded-2xl bg-secondary text-primary"><Server class="size-6" aria-hidden="true" /></span>
      <h2 class="text-lg font-bold">No machines yet</h2>
      <p class="max-w-md text-sm text-muted-foreground">Pick a region, an operating system and a size. Your machine is ready in about a minute and billed by the hour.</p>
      <Button v-if="auth.can('resources.manage')" as-child class="mt-1 h-11"><RouterLink :to="{ name: 'machine-create' }">Create your first machine</RouterLink></Button>
    </section>

    <template v-else>
      <div role="tablist" aria-label="Filter machines" class="flex gap-2">
        <button
          v-for="f in (['all', 'running', 'stopped'] as const)"
          :key="f"
          type="button"
          role="tab"
          :aria-selected="filter === f"
          class="rounded-full border px-3.5 py-1.5 text-sm font-semibold"
          :class="filter === f ? 'border-primary bg-accent text-accent-foreground' : 'bg-card text-muted-foreground hover:bg-muted'"
          @click="filter = f"
        >{{ { all: 'All', running: 'Running', stopped: 'Stopped or gone' }[f] }}</button>
      </div>
      <p v-if="!shown.length" class="text-muted-foreground">No machines with this status.</p>
      <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
        <RouterLink
          v-for="m in shown"
          :key="m.id"
          :to="{ name: 'machine', params: { id: m.id } }"
          class="flex flex-col gap-4 rounded-[22px] border bg-card p-5 transition-colors hover:border-primary/40"
          :class="['destroyed', 'failed'].includes(m.status) ? 'opacity-70' : ''"
        >
          <div class="flex items-start gap-3">
            <span class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-secondary font-mono text-sm font-bold text-primary">{{ m.image.name.slice(0, 2) }}</span>
            <div class="min-w-0 flex-1">
              <p class="truncate font-mono text-[15px] font-semibold">{{ m.name }}</p>
              <p class="truncate text-[13px] text-muted-foreground">{{ m.image.name }} · {{ m.region.name }}</p>
            </div>
            <MachineStatusBadge :status="m.status" :busy="m.busy" />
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
            <span class="font-mono font-semibold text-foreground">{{ formatMoney(m.price.amount.amount, m.price.amount.currency) }}</span>/{{ m.price.unit }}
            <template v-if="m.price.monthly && m.billing_cycle === 'hourly'"> · ≈ <span class="font-mono">{{ formatMoney(m.price.monthly.amount, m.price.monthly.currency) }}</span>/month</template>
            <template v-if="m.billing_cycle !== 'hourly'"> · {{ m.billing_cycle === 'annual' ? 'yearly' : 'monthly' }}</template>
          </p>
          <p v-else-if="m.failure_message" class="text-sm text-destructive">{{ m.failure_message }}</p>
        </RouterLink>
      </div>
    </template>
  </div>
</template>
