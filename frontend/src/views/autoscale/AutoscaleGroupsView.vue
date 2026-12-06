<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Layers, Plus, Trash2 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { toast } from 'vue-sonner'

import SearchBox from '@/components/compute/SearchBox.vue'
import StatusBadge from '@/components/compute/StatusBadge.vue'
import ViewToggle from '@/components/compute/ViewToggle.vue'
import DeleteByNameDialog from '@/components/layout/DeleteByNameDialog.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { autoscaleApi, type AutoscaleGroup } from '@/lib/autoscale'
import { dateText, dateTimeText, sinceText } from '@/lib/dates'
import { formatMoney } from '@/lib/onboarding'
import { matches } from '@/lib/search'
import { useViewMode } from '@/lib/viewMode'
import { useAuth } from '@/stores/auth'

/** The organization's autoscale groups, as cards or a table (as machines). Polls while one is busy. */
const auth = useAuth()
const org = computed(() => auth.organization!.id)
const view = useViewMode('autoscale-groups')
const { data: groups, error } = useQuery({
  queryKey: computed(() => ['autoscale-groups', org.value]),
  queryFn: () => autoscaleApi.list(org.value),
  refetchInterval: (q) => (q.state.data?.some((g) => g.busy) ? 3000 : false),
})
const search = ref('')
const shown = computed(() => (groups.value ?? []).filter((g) => matches(search.value, g.name, g.region.name, g.address ?? '', g.plan.name)))
const gone = (g: AutoscaleGroup) => ['deleted', 'failed'].includes(g.status)
const address = (g: AutoscaleGroup) => (g.address && g.load_balancer ? `${g.address}:${g.load_balancer.public_port}` : '—')

// Delete from the list: typed name, as on its page.
const queries = useQueryClient()
const deleting = ref<AutoscaleGroup | null>(null)
const deleteOpen = computed({ get: () => deleting.value !== null, set: (o) => { if (!o) deleting.value = null } })
const deletable = (g: AutoscaleGroup) => auth.can('resources.manage') && !['deleted', 'deleting'].includes(g.status)
async function remove(confirmName: string): Promise<void> {
  const target = deleting.value!
  await autoscaleApi.destroy(org.value, target.id, confirmName)
  await queries.invalidateQueries({ queryKey: ['autoscale-groups', org.value] })
  toast.success(`Deleting autoscale group ${target.name}`)
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Autoscale groups">
      <template #description><span>Machines behind a load balancer, added when busy and removed when idle.</span></template>
      <template #actions>
        <Button v-if="auth.can('resources.manage')" as-child><RouterLink :to="{ name: 'autoscale.create' }"><Plus class="size-4" aria-hidden="true" /><span class="hidden sm:inline">New autoscale group</span><span class="sm:hidden">New</span></RouterLink></Button>
      </template>
    </PageHeader>

    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <div v-else-if="!groups" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3"><Skeleton v-for="i in 3" :key="i" class="h-44 rounded-[22px]" /></div>
    <section v-else-if="!groups.length" class="flex flex-col items-center gap-3 rounded-[22px] border bg-card p-10 text-center">
      <span class="flex size-12 items-center justify-center rounded-2xl bg-secondary text-primary"><Layers class="size-6" aria-hidden="true" /></span>
      <h2 class="text-lg font-bold">No autoscale groups yet</h2>
      <p class="max-w-md text-sm text-muted-foreground">Run a web tier that grows with its load: the cloud adds machines when their CPU or memory is high and removes them when it falls.</p>
      <Button v-if="auth.can('resources.manage')" as-child class="mt-1"><RouterLink :to="{ name: 'autoscale.create' }">Create your first autoscale group</RouterLink></Button>
    </section>
    <template v-else>
      <div class="flex flex-wrap items-center justify-end gap-3">
        <SearchBox v-model="search" label="Search autoscale groups" class="min-w-0 flex-1 md:flex-none" />
        <ViewToggle v-model="view" class="shrink-0" />
      </div>
      <p v-if="!shown.length" class="text-muted-foreground">Nothing matches your search.</p>
      <div v-else-if="view === 'cards'" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
        <article v-for="g in shown" :key="g.id" class="relative flex min-w-0 flex-col gap-3 rounded-[22px] border bg-card p-6 transition-colors hover:border-primary/40" :class="gone(g) ? 'opacity-70' : ''">
          <div class="flex items-center gap-3">
            <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-secondary text-primary"><Layers class="size-5" aria-hidden="true" /></span>
            <div class="min-w-0 flex-1">
              <RouterLink :to="{ name: 'autoscale.show', params: { group: g.id } }" class="block truncate font-mono text-base font-semibold after:absolute after:inset-0 after:rounded-[22px]">{{ g.name }}</RouterLink>
              <p class="truncate text-[13px] text-muted-foreground">{{ g.region.name }} · {{ g.plan.name }}</p>
            </div>
            <StatusBadge :status="g.status" :busy="g.busy" />
            <Button v-if="deletable(g)" variant="danger-ghost" size="icon-sm" class="relative z-10" :aria-label="`Delete ${g.name}`" title="Delete" @click="deleting = g"><Trash2 class="size-4" aria-hidden="true" /></Button>
          </div>
          <p class="font-mono text-xl font-semibold tracking-tight">{{ g.member_count }} <span class="text-[13px] font-normal text-muted-foreground">of {{ g.min_members }}–{{ g.max_members }} machines</span></p>
          <p class="truncate font-mono text-[13px]">{{ address(g) }}</p>
          <p v-if="g.cost" class="font-mono text-[13px]">{{ formatMoney(g.cost.per_hour, g.cost.currency) }}/h now</p>
          <p v-if="g.failure_message && gone(g)" class="text-[13px] text-destructive">{{ g.failure_message }}</p>
          <p class="mt-auto truncate text-[13px] text-muted-foreground" :title="dateTimeText(g.created_at)">Created {{ dateText(g.created_at) }} · {{ sinceText(g.created_at) }}</p>
        </article>
      </div>
      <section v-else class="overflow-x-auto rounded-[22px] border bg-card">
        <table class="list-table min-w-[820px]">
          <thead><tr><th>Group</th><th>Status</th><th>Machines</th><th>Address</th><th>Cost now</th><th>Created</th><th><span class="sr-only">Actions</span></th></tr></thead>
          <tbody>
            <tr v-for="g in shown" :key="g.id" :class="gone(g) ? 'opacity-60' : ''">
              <td><RouterLink :to="{ name: 'autoscale.show', params: { group: g.id } }" class="font-mono font-semibold hover:underline">{{ g.name }}</RouterLink><span class="sub">{{ g.region.name }} · {{ g.plan.name }}</span></td>
              <td><StatusBadge :status="g.status" :busy="g.busy" /></td>
              <td class="font-mono">{{ g.member_count }}<span class="sub">{{ g.min_members }}–{{ g.max_members }}</span></td>
              <td class="font-mono">{{ address(g) }}</td>
              <td class="font-mono">{{ g.cost ? `${formatMoney(g.cost.per_hour, g.cost.currency)}/h` : '—' }}</td>
              <td class="whitespace-nowrap" :title="dateTimeText(g.created_at)">{{ dateText(g.created_at) }}<span class="sub">{{ sinceText(g.created_at) }}</span></td>
              <td class="w-10 text-right"><Button v-if="deletable(g)" variant="danger-ghost" size="icon-sm" :aria-label="`Delete ${g.name}`" title="Delete" @click="deleting = g"><Trash2 class="size-4" aria-hidden="true" /></Button></td>
            </tr>
          </tbody>
        </table>
      </section>
    </template>
    <DeleteByNameDialog v-if="deleting" v-model:open="deleteOpen" :name="deleting.name" description="Its machines are removed and their charges stop." confirm="Delete group" :remove="remove"
      notice="Its machines are destroyed with their disks. This can't be undone." />
  </div>
</template>
