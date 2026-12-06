<script setup lang="ts">
import NoticeBox from '@/components/layout/NoticeBox.vue'
import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/vue-query'
import { refDebounced } from '@vueuse/core'
import { Camera, Disc3, HardDrive, RotateCcw, Trash2, X } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { toast } from 'vue-sonner'

import FilterTabs from '@/components/compute/FilterTabs.vue'
import SearchBox from '@/components/compute/SearchBox.vue'
import StatusBadge from '@/components/compute/StatusBadge.vue'
import ListPager from '@/components/layout/ListPager.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import SectionTabs from '@/components/layout/SectionTabs.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import CreateTemplateDialog from '@/components/images/CreateTemplateDialog.vue'
import SnapshotToVolumeDialog from '@/components/storage/SnapshotToVolumeDialog.vue'
import TakeSnapshotDialog from '@/components/storage/TakeSnapshotDialog.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { snapshotApi, type Snapshot } from '@/lib/compute'
import { dateTimeShort } from '@/lib/dates'
import { formatMoney } from '@/lib/onboarding'
import { useProjects } from '@/lib/projects'
import { useAuth } from '@/stores/auth'
import { startTask } from '@/lib/tasks'

/**
 * Snapshots of machines (all their disks, CloudStack VM snapshots) and of volumes, one tab each (/snapshots/machines,
 * /snapshots/volumes). `?of=` keeps the list to one machine or volume (linked from their menus).
 */
const auth = useAuth()
const route = useRoute()
const router = useRouter()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
const canManage = computed(() => auth.can('resources.manage'))
const kind = computed<'machine' | 'volume'>({
  get: () => (route.params.tab === 'volumes' ? 'volume' : 'machine'),
  set: (k) => { router.replace({ name: 'snapshots.index', params: { tab: k === 'volume' ? 'volumes' : undefined } }) },
})
const kinds = [{ value: 'machine' as const, label: 'Machines' }, { value: 'volume' as const, label: 'Volumes' }]
const of = computed(() => (typeof route.query.of === 'string' ? route.query.of : null))
const clearOf = () => router.replace({ name: 'snapshots.index', params: route.params, query: {} })

const filter = ref<'all' | 'ready' | 'busy' | 'failed'>('all')
const page = ref(1)
const search = ref('')
const q = refDebounced(computed(() => search.value.trim()), 300)
const { currentId: projectId } = useProjects(org)
watch([kind, filter, q, of, projectId], () => { page.value = 1 })
const { data, error } = useQuery({
  queryKey: computed(() => ['snapshots', org.value, kind.value, filter.value, page.value, q.value, of.value, projectId.value]),
  queryFn: () => snapshotApi.list(org.value, { kind: kind.value, status: filter.value, page: page.value, q: q.value || undefined, project_id: projectId.value ?? undefined,
    ...(of.value ? (kind.value === 'machine' ? { virtual_machine_id: of.value } : { volume_id: of.value }) : {}) }),
  placeholderData: keepPreviousData,
  refetchInterval: (query) => (query.state.data?.data.some((s) => s.busy) ? 3000 : false),
})
const list = computed(() => data.value?.data ?? [])
const tabs = computed(() => [
  { value: 'all' as const, label: 'All', count: data.value?.meta.counts.all },
  { value: 'ready' as const, label: 'Ready', count: data.value?.meta.counts.ready },
  { value: 'busy' as const, label: 'In progress', count: data.value?.meta.counts.busy },
  { value: 'failed' as const, label: 'Failed', count: data.value?.meta.counts.failed },
])
const ofName = computed(() => (of.value ? list.value.find((s) => s.of?.id === of.value)?.of?.name ?? (typeof route.query.name === 'string' ? route.query.name : 'the chosen one') : null))
const price = computed(() => data.value?.meta.per_gb?.monthly)
const subjectLink = (s: Snapshot) => (s.of === null ? null : s.kind === 'machine' ? { name: 'virtual-machines.show', params: { virtualMachine: s.of.id } } : { name: 'volumes.index' })
const refresh = () => queries.invalidateQueries({ queryKey: ['snapshots', org.value] })

// Quick create opens the form at once (?take=1).
const taking = ref(route.query.take === '1')
const taken = async () => { await refresh(); startTask('Taking the snapshot') }

// Revert and delete ask first: a revert loses what was written since; a delete can't be undone.
const toTemplate = ref<{ id: string; name: string; region_id: string; size_gb: number } | null>(null)
const toTemplateOpen = ref(false)
const templateFrom = (s: Snapshot) => { toTemplate.value = { id: s.id, name: s.of?.name ?? s.name, region_id: s.of?.region_id ?? '', size_gb: s.size_gb }; toTemplateOpen.value = true }
const toVolume = ref<Snapshot | null>(null)
const toVolumeOpen = ref(false)
const confirming = ref<{ action: 'revert' | 'delete'; snapshot: Snapshot } | null>(null)
const confirmOpen = ref(false)
const ask = (action: 'revert' | 'delete', snapshot: Snapshot) => { confirming.value = { action, snapshot }; confirmOpen.value = true }
const confirmText = computed(() => {
  const c = confirming.value
  if (c?.action === 'revert') {
    return c.snapshot.kind === 'machine'
      ? { title: `Revert ${c.snapshot.of?.name} to ${c.snapshot.name}?`, description: 'All its disks go back to how they were when the snapshot was taken; everything written since is lost. The machine must be stopped, and stays stopped.', label: 'Revert machine' }
      : { title: `Revert ${c.snapshot.of?.name} to ${c.snapshot.name}?`, description: 'The volume goes back to how it was when the snapshot was taken; everything written since is lost. Its machine must be stopped (or the volume detached).', label: 'Revert volume' }
  }
  return { title: `Delete ${c?.snapshot.name}?`, description: 'The snapshot is deleted and its billing stops. This cannot be undone.', label: 'Delete snapshot' }
})
async function confirmed(): Promise<void> {
  const c = confirming.value!
  try {
    await (c.action === 'revert' ? snapshotApi.revert(org.value, c.snapshot.id) : snapshotApi.remove(org.value, c.snapshot.id))
    await refresh()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Snapshots">
      <template #description>Copies to go back to: of a machine (all its disks) or of one volume. Billed per GB while kept<template v-if="price">, {{ formatMoney(price.amount, price.currency) }} per GB a month before tax</template>.</template>
      <template #actions>
        <Button v-if="canManage && data?.meta.offered" @click="taking = true"><Camera class="size-4" aria-hidden="true" />Take snapshot</Button>
      </template>
    </PageHeader>

    <div class="flex flex-wrap items-center gap-3">
      <SectionTabs v-model="kind" :options="kinds" label="Snapshots of" />
      <FilterTabs v-model="filter" :options="tabs" label="Filter snapshots" class="min-w-0 flex-[1_1_100%] sm:flex-1" />
      <SearchBox v-model="search" label="Search snapshots" placeholder="Search by name" class="min-w-0 flex-1 md:ml-auto md:flex-none" />
    </div>
    <p v-if="of" class="-mt-3 flex items-center gap-2 text-sm text-muted-foreground">
      Only <span class="font-mono font-semibold text-foreground">{{ ofName }}</span>
      <Button variant="ghost" size="sm" class="h-7 px-2" @click="clearOf"><X class="size-3.5" aria-hidden="true" />Show all</Button>
    </p>

    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!data" class="h-64 rounded-[22px]" />
    <section v-else-if="!list.length" class="flex flex-col items-center gap-3 rounded-[22px] border bg-card p-10 text-center">
      <span class="flex size-12 items-center justify-center rounded-2xl bg-secondary text-primary"><Camera class="size-6" aria-hidden="true" /></span>
      <h2 class="text-lg font-bold">{{ q || filter !== 'all' ? 'Nothing matches' : kind === 'machine' ? 'No machine snapshots yet' : 'No volume snapshots yet' }}</h2>
      <p class="max-w-md text-sm text-muted-foreground">{{ kind === 'machine' ? 'Take one before an upgrade or a risky change: revert the whole machine if it goes wrong.' : 'Take one of a volume to keep its data as it is now; revert to it later.' }}</p>
      <NoticeBox v-if="!data.meta.offered">Snapshots aren't available right now. <RouterLink :to="{ name: 'support.new', query: { category: 'storage', subject: 'Please enable snapshots for us' } }" class="font-semibold text-primary underline underline-offset-2">Ask our team</RouterLink>.</NoticeBox>
    </section>

    <section v-else class="overflow-hidden rounded-[22px] border bg-card">
      <!-- Desktop: a table; phones: each snapshot as a block. -->
      <table class="list-table hidden md:table">
        <thead>
          <tr>
            <th>Snapshot</th>
            <th>{{ kind === 'machine' ? 'Machine' : 'Volume' }}</th>
            <th class="text-right">Size</th>
            <th>Taken</th>
            <th>Status</th>
            <th><span class="sr-only">Actions</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="s in list" :key="s.id" class="border-t">
            <td><span class="font-mono font-semibold">{{ s.name }}</span><span v-if="s.with_memory" class="ml-2 rounded-full bg-secondary px-2 py-0.5 text-[11px] font-semibold text-secondary-foreground">+ memory</span><span v-if="s.failure_message" class="block text-xs text-destructive">{{ s.failure_message }}</span></td>
            <td>
              <RouterLink v-if="subjectLink(s)" :to="subjectLink(s)!" class="font-mono text-primary hover:underline">{{ s.of?.name }}</RouterLink>
              <span v-else class="text-muted-foreground">Deleted</span>
            </td>
            <td class="text-right font-mono">{{ s.size_gb }} GB</td>
            <td class="text-[13px] text-muted-foreground">{{ dateTimeShort(s.created_at) }}</td>
            <td><StatusBadge :status="s.status" :busy="s.busy" /></td>
            <td class="text-right whitespace-nowrap">
              <template v-if="canManage">
                <Button v-if="s.status === 'ready' && s.of" variant="outline" size="sm" class="bg-card shadow-none" @click="ask('revert', s)"><RotateCcw class="size-4" aria-hidden="true" />Revert</Button>
                <Button v-if="kind === 'volume' && s.status === 'ready' && s.of" variant="outline" size="sm" class="ml-1 bg-card shadow-none" @click="toVolume = s; toVolumeOpen = true"><HardDrive class="size-4" aria-hidden="true" />Create volume</Button>
                <Button v-if="kind === 'volume' && s.status === 'ready' && s.of?.disk === 'boot'" variant="outline" size="sm" class="ml-1 bg-card shadow-none" @click="templateFrom(s)"><Disc3 class="size-4" aria-hidden="true" />Create template</Button>
                <Button variant="danger-ghost" size="icon-sm" v-if="s.status === 'ready' || s.status === 'failed'" class="ml-1" :aria-label="`Delete ${s.name}`" @click="ask('delete', s)"><Trash2 class="size-4" aria-hidden="true" /></Button>
              </template>
            </td>
          </tr>
        </tbody>
      </table>
      <ul class="divide-y md:hidden">
        <li v-for="s in list" :key="s.id" class="flex flex-col gap-2 px-4 py-3.5">
          <div class="flex items-start gap-2">
            <span class="min-w-0 flex-1">
              <span class="block truncate font-mono font-semibold">{{ s.name }}</span>
              <span class="block text-[13px] text-muted-foreground">{{ s.of?.name ?? 'Deleted' }} · {{ s.size_gb }} GB · {{ dateTimeShort(s.created_at) }}</span>
              <span v-if="s.failure_message" class="block text-xs text-destructive">{{ s.failure_message }}</span>
            </span>
            <StatusBadge :status="s.status" :busy="s.busy" />
          </div>
          <div v-if="canManage && (s.status === 'ready' || s.status === 'failed')" class="flex gap-2">
            <Button v-if="s.status === 'ready' && s.of" variant="outline" size="sm" class="bg-card shadow-none" @click="ask('revert', s)"><RotateCcw class="size-4" aria-hidden="true" />Revert</Button>
            <Button v-if="kind === 'volume' && s.status === 'ready' && s.of" variant="outline" size="sm" class="bg-card shadow-none" @click="toVolume = s; toVolumeOpen = true"><HardDrive class="size-4" aria-hidden="true" />Create volume</Button>
            <Button v-if="kind === 'volume' && s.status === 'ready' && s.of?.disk === 'boot'" variant="outline" size="sm" class="bg-card shadow-none" @click="templateFrom(s)"><Disc3 class="size-4" aria-hidden="true" />Template</Button>
            <Button variant="danger-outline" size="sm" @click="ask('delete', s)"><Trash2 class="size-4" aria-hidden="true" />Delete</Button>
          </div>
        </li>
      </ul>
      <ListPager v-model="page" :meta="data.meta" label="snapshots" class="border-t px-5 py-3" />
    </section>

    <CreateTemplateDialog v-model:open="toTemplateOpen" :org="org" from="snapshot" :source="toTemplate" />
    <SnapshotToVolumeDialog v-model:open="toVolumeOpen" :org="org" :snapshot="toVolume" />
    <TakeSnapshotDialog v-model:open="taking" :org="org" :kind="kind" :subject="of" :project-id="projectId" @taken="taken" />
    <ConfirmDialog v-model:open="confirmOpen" :title="confirmText.title" :description="confirmText.description" :confirm="confirmText.label" @confirmed="confirmed" />
  </div>
</template>
