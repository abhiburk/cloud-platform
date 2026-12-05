<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { ArrowUpCircle, Download, MoreHorizontal, Play, Power, Scaling, Trash2, Wand2 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import CostChange from '@/components/kubernetes/CostChange.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Switch } from '@/components/ui/switch'
import { errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { memory } from '@/lib/compute'
import { kubernetesApi, type Cluster, type ClusterEstimate } from '@/lib/kubernetes'
import { formatMoney } from '@/lib/onboarding'
import { startTask } from '@/lib/tasks'

/**
 * A cluster's actions (docs/KUBERNETES.md): start or stop; scale (workers, node plan); autoscaling; upgrade; the
 * kubeconfig; delete (typed name). As buttons on its page (Scale first, the rest under ⋯) or a ⋯ menu in lists.
 */
const props = defineProps<{ org: string; cluster: Cluster; variant?: 'menu' | 'buttons' }>()
const queries = useQueryClient()
const busy = ref(false)
const c = computed(() => props.cluster)
const idle = computed(() => !c.value.busy)
const running = computed(() => c.value.status === 'running' && idle.value)
const deletable = computed(() => idle.value && ['running', 'stopped', 'alert', 'failed'].includes(c.value.status))

async function done(next: Cluster, task: string): Promise<void> {
  queries.setQueryData(['kubernetes-cluster', props.org, next.id], { ...props.cluster, ...next })
  await queries.invalidateQueries({ queryKey: ['kubernetes', props.org] })
  startTask(`${task} cluster ${props.cluster.name}`)
}
async function run(work: () => Promise<Cluster>, task: string): Promise<boolean> {
  busy.value = true
  try {
    await done(await work(), task)
    return true
  } catch (e) {
    toast.error(errorMessage(e))
    return false
  } finally {
    busy.value = false
  }
}

const stopOpen = ref(false)
const start = () => run(() => kubernetesApi.act(props.org, c.value.id, 'start'), 'Starting')
const stop = () => run(() => kubernetesApi.act(props.org, c.value.id, 'stop'), 'Stopping')

// Scale: workers and the node plan (plans meeting the version's minimum, in the cluster's region).
const scaleOpen = ref(false)
const scale = ref({ workers: 1, plan: '' })
const errors = ref<FieldErrors>({})
const { data: options } = useQuery({ queryKey: computed(() => ['kubernetes-options', props.org]), queryFn: () => kubernetesApi.options(props.org), enabled: scaleOpen })
const plans = computed(() => options.value?.regions.find((r) => r.id === c.value.region.id)?.plans ?? [])
function openScale(): void {
  scale.value = { workers: c.value.workers, plan: c.value.plan.id }
  errors.value = {}
  scaleOpen.value = true
}
// What the cluster costs after scaling (CloudBill's prices for the new workers and plan), next to now.
const estimateFor = (workers: number, plan: string) => kubernetesApi.estimate(props.org, { region_id: c.value.region.id, size_id: plan, workers, ha: c.value.ha, node_disk_gb: c.value.node_disk_gb ?? null })
const scaleWorkers = computed(() => (c.value.autoscaling ? c.value.workers : scale.value.workers))
const scaleChanged = computed(() => scaleWorkers.value !== c.value.workers || scale.value.plan !== c.value.plan.id)
const { data: scaleAfter, isFetching: scalePricing } = useQuery({
  queryKey: computed(() => ['kubernetes-estimate', props.org, c.value.id, scaleWorkers.value, scale.value.plan]),
  queryFn: () => estimateFor(scaleWorkers.value, scale.value.plan),
  enabled: computed(() => scaleOpen.value && scaleChanged.value && scaleWorkers.value >= 1 && !!scale.value.plan),
  retry: false,
})
const scaleRows = computed(() => [
  { label: 'Per hour', before: c.value.cost?.per_hour ?? null, after: scaleAfter.value?.per_hour ?? null },
  { label: 'About a month', before: c.value.cost?.per_month ?? null, after: scaleAfter.value?.per_month ?? null },
])
async function saveScale(): Promise<void> {
  errors.value = {}
  busy.value = true
  try {
    await done(await kubernetesApi.scale(props.org, c.value.id, { workers: c.value.autoscaling ? null : scale.value.workers, size_id: scale.value.plan === c.value.plan.id ? null : scale.value.plan }), 'Scaling')
    scaleOpen.value = false
  } catch (e) {
    errors.value = fieldErrors(e) ?? { workers: errorMessage(e) }
  } finally {
    busy.value = false
  }
}

// Autoscaling: on with a minimum and maximum of workers, or off.
const autoOpen = ref(false)
const auto = ref({ enabled: false, min: 1, max: 3 })
function openAuto(): void {
  auto.value = { enabled: !!c.value.autoscaling, min: c.value.autoscaling?.min ?? Math.max(1, c.value.workers), max: c.value.autoscaling?.max ?? c.value.workers + 2 }
  errors.value = {}
  autoOpen.value = true
}
// Autoscaling's range: the cost a month at its minimum and maximum workers, next to now.
const autoRange = (n: number) => useQuery({
  queryKey: computed(() => ['kubernetes-estimate', props.org, c.value.id, n === 0 ? auto.value.min : auto.value.max, c.value.plan.id]),
  queryFn: () => estimateFor(n === 0 ? auto.value.min : auto.value.max, c.value.plan.id),
  enabled: computed(() => autoOpen.value && auto.value.enabled && auto.value.min >= 1 && auto.value.max >= auto.value.min),
  retry: false,
})
const { data: autoMin, isFetching: minPricing } = autoRange(0)
const { data: autoMax, isFetching: maxPricing } = autoRange(1)
const autoRows = computed(() => {
  const min = autoMin.value as ClusterEstimate | undefined
  const max = autoMax.value as ClusterEstimate | undefined
  const minLabel = `At ${auto.value.min} worker${auto.value.min === 1 ? '' : 's'} (minimum)`
  const maxLabel = `At ${auto.value.max} worker${auto.value.max === 1 ? '' : 's'} (maximum)`
  return [
    { label: `${minLabel}, per hour`, before: c.value.cost?.per_hour ?? null, after: min?.per_hour ?? null },
    { label: `${minLabel}, a month`, before: c.value.cost?.per_month ?? null, after: min?.per_month ?? null },
    { label: `${maxLabel}, per hour`, before: c.value.cost?.per_hour ?? null, after: max?.per_hour ?? null },
    { label: `${maxLabel}, a month`, before: c.value.cost?.per_month ?? null, after: max?.per_month ?? null },
  ]
})
async function saveAuto(): Promise<void> {
  errors.value = {}
  busy.value = true
  try {
    await done(await kubernetesApi.autoscaling(props.org, c.value.id, auto.value.enabled ? { enabled: true, min_workers: auto.value.min, max_workers: auto.value.max } : { enabled: false }), 'Scaling')
    autoOpen.value = false
  } catch (e) {
    errors.value = fieldErrors(e) ?? { max_workers: errorMessage(e) }
  } finally {
    busy.value = false
  }
}

// Upgrade: to one of the newer versions offered (only on the cluster's page, where they are known).
const upgradeOpen = ref(false)
const upgradeTo = ref('')
const upgrades = computed(() => c.value.upgrades ?? [])
async function saveUpgrade(): Promise<void> {
  if (await run(() => kubernetesApi.upgrade(props.org, c.value.id, upgradeTo.value), 'Upgrading')) upgradeOpen.value = false
}

async function kubeconfig(): Promise<void> {
  try {
    await kubernetesApi.downloadKubeconfig(props.org, c.value.id, c.value.name)
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

const deleteOpen = ref(false)
const confirmName = ref('')
const deleteError = ref('')
async function remove(): Promise<void> {
  deleteError.value = ''
  busy.value = true
  try {
    await done(await kubernetesApi.destroy(props.org, c.value.id, confirmName.value.trim()), 'Deleting')
    deleteOpen.value = false
  } catch (e) {
    deleteError.value = fieldErrors(e)?.confirm_name ?? errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div v-if="!['deleted', 'deleting'].includes(cluster.status)" class="flex flex-wrap items-center gap-2">
    <template v-if="variant === 'buttons'">
      <Button v-if="cluster.status === 'stopped'" variant="outline" class="bg-card shadow-none" :disabled="busy || !idle" @click="start"><Play class="size-4" aria-hidden="true" />Start</Button>
      <Button v-else variant="outline" class="bg-card shadow-none" :disabled="busy || !running" @click="stopOpen = true"><Power class="size-4" aria-hidden="true" />Stop</Button>
      <Button variant="outline" class="bg-card shadow-none" :disabled="busy || !running" @click="openScale"><Scaling class="size-4" aria-hidden="true" />Scale</Button>
    </template>
    <DropdownMenu>
      <DropdownMenuTrigger as-child>
        <Button :variant="variant === 'buttons' ? 'outline' : 'ghost'" size="icon" :class="variant === 'buttons' ? 'bg-card shadow-none' : 'relative z-10 size-8'" :aria-label="`Actions for ${cluster.name}`" :disabled="busy"><MoreHorizontal class="size-4" aria-hidden="true" /></Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" class="w-52">
        <template v-if="variant !== 'buttons'">
          <DropdownMenuItem v-if="cluster.status === 'stopped'" :disabled="!idle" @select="start"><Play class="size-4" aria-hidden="true" />Start</DropdownMenuItem>
          <DropdownMenuItem v-else :disabled="!running" @select="stopOpen = true"><Power class="size-4" aria-hidden="true" />Stop…</DropdownMenuItem>
          <DropdownMenuItem :disabled="!running" @select="openScale"><Scaling class="size-4" aria-hidden="true" />Scale…</DropdownMenuItem>
        </template>
        <DropdownMenuItem :disabled="!running" @select="openAuto"><Wand2 class="size-4" aria-hidden="true" />Autoscaling…</DropdownMenuItem>
        <DropdownMenuItem v-if="upgrades.length" :disabled="!running" @select="upgradeTo = upgrades[0]!.id; upgradeOpen = true"><ArrowUpCircle class="size-4" aria-hidden="true" />Upgrade version…</DropdownMenuItem>
        <DropdownMenuItem :disabled="cluster.status !== 'running'" @select="kubeconfig"><Download class="size-4" aria-hidden="true" />Download kubeconfig</DropdownMenuItem>
        <DropdownMenuSeparator />
        <DropdownMenuItem class="text-destructive focus:text-destructive" :disabled="!deletable" @select="confirmName = ''; deleteError = ''; deleteOpen = true"><Trash2 class="size-4" aria-hidden="true" />Delete…</DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>

    <ConfirmDialog v-model:open="stopOpen" :title="`Stop ${cluster.name}?`" confirm="Stop cluster"
      description="Its nodes shut down and workloads stop until you start it again. A stopped cluster stays billed (its nodes, disks and IP stay reserved), as stopped machines do." @confirmed="stop" />

    <Dialog v-model:open="scaleOpen">
      <DialogContent class="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>Scale {{ cluster.name }}</DialogTitle>
          <DialogDescription>Add or remove worker nodes, or move every node to another plan. New nodes are billed from when they run; removed ones stop being billed.</DialogDescription>
        </DialogHeader>
        <form class="flex flex-col gap-4" @submit.prevent="saveScale">
          <FormField id="scale-workers" label="Worker nodes" :error="errors.workers" :hint="cluster.autoscaling ? 'Autoscaling sets the workers: turn it off to choose them.' : `1 to ${options?.max_workers ?? 50}.`">
            <Input id="scale-workers" v-model.number="scale.workers" type="number" min="1" :max="options?.max_workers ?? 50" class="h-10 max-w-32" :disabled="!!cluster.autoscaling" />
          </FormField>
          <FormField id="scale-plan" label="Node plan" :error="errors.size_id" hint="Every node (control and workers) moves to it.">
            <Select v-model="scale.plan">
              <SelectTrigger id="scale-plan" class="h-10 w-full"><SelectValue /></SelectTrigger>
              <SelectContent><SelectItem v-for="p in plans.length ? plans : [{ id: cluster.plan.id, name: cluster.plan.name ?? '', cpu: cluster.plan.cpu ?? 0, memory_mb: cluster.plan.memory_mb ?? 0, price_per_hour: null }]" :key="p.id" :value="p.id">{{ p.name }} · {{ p.cpu }} vCPU · {{ memory(p.memory_mb) }}{{ p.price_per_hour ? ` · ${formatMoney(p.price_per_hour.amount, p.price_per_hour.currency)}/h per node` : '' }}{{ p.id === cluster.plan.id ? ' (current)' : '' }}</SelectItem></SelectContent>
            </Select>
          </FormField>
          <CostChange v-if="scaleChanged && c.cost" :rows="scaleRows" :currency="c.cost.currency" :fetching="scalePricing">
            <p class="mt-2 text-[12px] text-muted-foreground">Billed by the hour from when the change is done: {{ scaleWorkers > c.workers ? 'new nodes from when they join' : scaleWorkers < c.workers ? 'removed nodes stop being billed when they leave' : 'every node at the new plan\'s rate' }}. Tax is added on each invoice.</p>
          </CostChange>
          <DialogFooter>
            <Button type="button" variant="outline" @click="scaleOpen = false">Cancel</Button>
            <Button type="submit" :disabled="busy">Scale cluster</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>

    <Dialog v-model:open="autoOpen">
      <DialogContent class="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>Autoscaling</DialogTitle>
          <DialogDescription>Kubernetes adds workers when pods can't be scheduled and removes idle ones, between the minimum and maximum. Each node is billed while it runs.</DialogDescription>
        </DialogHeader>
        <form class="flex flex-col gap-4" @submit.prevent="saveAuto">
          <label class="flex items-center justify-between gap-3 text-sm font-medium">Scale workers automatically<Switch v-model="auto.enabled" aria-label="Autoscaling" /></label>
          <div v-if="auto.enabled" class="grid grid-cols-2 gap-3">
            <FormField id="auto-min" label="Minimum workers" :error="errors.min_workers"><Input id="auto-min" v-model.number="auto.min" type="number" min="1" class="h-10" /></FormField>
            <FormField id="auto-max" label="Maximum workers" :error="errors.max_workers"><Input id="auto-max" v-model.number="auto.max" type="number" min="1" class="h-10" /></FormField>
          </div>
          <p v-if="!auto.enabled && errors.max_workers" class="text-sm text-destructive">{{ errors.max_workers }}</p>
          <CostChange v-if="auto.enabled && c.cost" :rows="autoRows" :currency="c.cost.currency" after-label="With autoscaling" :fetching="minPricing || maxPricing">
            <p class="mt-2 text-[12px] text-muted-foreground">Now: {{ c.workers }} worker{{ c.workers === 1 ? '' : 's' }}. Each hour is billed at the workers running in it, between the minimum and maximum rates; a month never costs more than at the maximum. Tax is added on each invoice.</p>
          </CostChange>
          <p v-else-if="!auto.enabled && c.autoscaling" class="rounded-xl bg-muted p-3 text-[13px] text-muted-foreground">Off: the workers stay at {{ c.workers }} and cost {{ c.cost ? `${formatMoney(c.cost.per_hour, c.cost.currency)} an hour (about ${formatMoney(c.cost.per_month, c.cost.currency)} a month)` : 'as now' }}.</p>
          <DialogFooter>
            <Button type="button" variant="outline" @click="autoOpen = false">Cancel</Button>
            <Button type="submit" :disabled="busy">Save</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>

    <Dialog v-model:open="upgradeOpen">
      <DialogContent class="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>Upgrade {{ cluster.name }}</DialogTitle>
          <DialogDescription>From Kubernetes {{ cluster.version.name }}. Nodes are upgraded one at a time; check your workloads support the new version first. It can't be undone.</DialogDescription>
        </DialogHeader>
        <Select v-model="upgradeTo">
          <SelectTrigger class="h-10 w-full" aria-label="Version"><SelectValue /></SelectTrigger>
          <SelectContent><SelectItem v-for="v in upgrades" :key="v.id" :value="v.id">Kubernetes {{ v.name }}</SelectItem></SelectContent>
        </Select>
        <DialogFooter>
          <Button type="button" variant="outline" @click="upgradeOpen = false">Cancel</Button>
          <Button :disabled="busy || !upgradeTo" @click="saveUpgrade">Upgrade</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <Dialog v-model:open="deleteOpen">
      <DialogContent class="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>Delete {{ cluster.name }}?</DialogTitle>
          <DialogDescription>Its nodes and everything on them are deleted for good, with the network and public IP CloudStack made for it. Charges stop once it is gone.</DialogDescription>
        </DialogHeader>
        <form class="flex flex-col gap-3" @submit.prevent="remove">
          <label :for="`confirm-cluster-${cluster.id}`" class="text-sm">Type <span class="font-mono font-semibold">{{ cluster.name }}</span> to confirm</label>
          <Input :id="`confirm-cluster-${cluster.id}`" v-model="confirmName" class="h-10 font-mono" autocomplete="off" spellcheck="false" :aria-invalid="!!deleteError" />
          <p v-if="deleteError" class="text-sm font-medium text-destructive">{{ deleteError }}</p>
          <DialogFooter>
            <Button type="button" variant="outline" @click="deleteOpen = false">Cancel</Button>
            <Button type="submit" class="bg-destructive text-white hover:bg-destructive/90" :disabled="busy || confirmName.trim() !== cluster.name">Delete cluster</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  </div>
</template>
