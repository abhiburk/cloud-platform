<script setup lang="ts">
import { dateTimeShort, dateTimeText } from '@/lib/dates'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Copy, HardDrive, KeyRound, Maximize2, Receipt, RefreshCw } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { toast } from 'vue-sonner'

import CountryFlag from '@/components/catalog/CountryFlag.vue'
import ImageIcon from '@/components/catalog/ImageIcon.vue'
import CopyButton from '@/components/compute/CopyButton.vue'
import MachineActions from '@/components/compute/MachineActions.vue'
import MachineMetricsTab from '@/components/compute/MachineMetricsTab.vue'
import UsageNow from '@/components/compute/UsageNow.vue'
import StatusBadge from '@/components/compute/StatusBadge.vue'
import VolumeActions from '@/components/compute/VolumeActions.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { DropdownMenuItem } from '@/components/ui/dropdown-menu'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage, fieldErrors } from '@/lib/api'
import SpendSoFar from '@/components/billing/SpendSoFar.vue'
import { computeApi, cycleLabel, memory, storageApi, unitShort, type BillingCycle, type Machine } from '@/lib/compute'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/**
 * One machine (design "B3"): a toolbar of actions above the tabs; a side panel with who it is, how to reach it, where it
 * runs and what it costs; tabs for metrics, disks, networking, billing and activity (/virtual-machines/:id/:tab). Polls while it
 * is changing.
 */
const auth = useAuth()
const route = useRoute()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
const id = computed(() => String(route.params.virtualMachine))
const canManage = computed(() => auth.can('resources.manage'))

const { data: machine, error } = useQuery({
  queryKey: computed(() => ['machine', org.value, id.value]),
  queryFn: () => computeApi.machine(org.value, id.value),
  refetchInterval: (q) => (q.state.data?.busy ? 3000 : false),
})

function updated(m: Machine): void {
  queries.setQueryData(['machine', org.value, id.value], m)
  queries.invalidateQueries({ queryKey: ['machines', org.value] })
}

// A new Windows machine's Administrator password, handed over in memory by the create page: shown once.
const initialPassword = ref<string | null>(typeof history.state?.initialPassword === 'string' ? history.state.initialPassword : null)
if (initialPassword.value) history.replaceState({ ...history.state, initialPassword: undefined }, '')

// Changing billing: the options CloudBill prices for this size, and CloudBill's total for the first period.
const { data: catalog } = useQuery({ queryKey: computed(() => ['catalog', org.value]), queryFn: () => computeApi.catalog(org.value), staleTime: 5 * 60 * 1000 })
const sizePrices = computed(() => catalog.value?.sizes.find((s) => s.id === machine.value?.size.id)?.prices)
// Resizing (sizes without a disk only, while stopped): CPU and memory change, the disks stay.
const resizeOpen = ref(false)
const resizeTo = ref('')
const resizeError = ref('')
const resizeChoices = computed(() => (catalog.value?.sizes ?? []).filter((s) => s.disk_gb === 0 && s.prices[machine.value?.billing_cycle ?? 'hourly']))
function openResize(): void { resizeTo.value = ''; resizeError.value = ''; resizeOpen.value = true }
async function resize(): Promise<void> {
  resizing.value = true
  resizeError.value = ''
  try {
    updated(await computeApi.resize(org.value, id.value, resizeTo.value))
    resizeOpen.value = false
    toast.success('Resizing', { description: 'It stays stopped; start it when the new size is in place.' })
  } catch (e) {
    resizeError.value = fieldErrors(e)?.size_id ?? errorMessage(e)
  } finally {
    resizing.value = false
  }
}
const resizing = ref(false)
// Refresh: the machine (its status from the provider), its disks and its metrics.
const refreshing = ref(false)
async function refresh(): Promise<void> {
  refreshing.value = true
  try {
    await Promise.all([
      queries.invalidateQueries({ queryKey: ['machine', org.value, id.value] }),
      queries.invalidateQueries({ queryKey: ['volumes', org.value, id.value] }),
      queries.invalidateQueries({ queryKey: ['machine-metrics', org.value, id.value] }),
    ])
  } finally {
    refreshing.value = false
  }
}
const resizable = computed(() => canManage.value && !!machine.value?.boot_disk_separate && ['running', 'stopped'].includes(machine.value.status))
const canChangeBilling = computed(() => canManage.value && ['running', 'stopped'].includes(machine.value?.status ?? '') && (sizePrices.value ? Object.values(sizePrices.value).filter(Boolean).length > 1 : false))

const tabs = [{ key: 'metrics', label: 'Metrics' }, { key: 'disks', label: 'Disks' }, { key: 'networking', label: 'Networking' }, { key: 'billing', label: 'Billing' }, { key: 'activity', label: 'Activity' }] as const
const tab = computed(() => tabs.find((t) => t.key === route.params.tab)?.key ?? tabs[0].key)
const billingOpen = ref(false)
const newCycle = ref<BillingCycle>('hourly')
const billingError = ref('')
watch(billingOpen, (open) => { if (open && machine.value) { newCycle.value = machine.value.billing_cycle; billingError.value = '' } })
const { data: billingEstimate } = useQuery({
  queryKey: computed(() => ['machine-estimate', org.value, machine.value?.size.id, machine.value?.public_ipv4, newCycle.value, machine.value?.image.id]),
  queryFn: () => computeApi.estimate(org.value, { size_id: machine.value!.size.id, image_id: machine.value!.image.id, public_ipv4: machine.value!.public_ipv4, billing_cycle: newCycle.value }),
  enabled: computed(() => billingOpen.value && !!machine.value && newCycle.value !== machine.value.billing_cycle),
})
const changing = ref(false)
async function changeBilling(): Promise<void> {
  changing.value = true
  billingError.value = ''
  try {
    updated(await computeApi.changeBilling(org.value, id.value, newCycle.value))
    queries.invalidateQueries({ queryKey: ['billing-balance', org.value] })
    billingOpen.value = false
    toast.success(`Billing changed to ${cycleLabel[newCycle.value].toLowerCase()}`)
  } catch (e) {
    billingError.value = fieldErrors(e)?.billing_cycle ?? errorMessage(e)
  } finally {
    changing.value = false
  }
}

// Its data volumes (they outlive the machine), including ones on their way to it.
const { data: volumes } = useQuery({
  queryKey: computed(() => ['volumes', org.value, id.value]),
  queryFn: () => storageApi.volumes(org.value, { virtual_machine_id: id.value, per_page: 100 }),
  refetchInterval: (q) => (q.state.data?.data.some((v) => v.busy) ? 3000 : false),
})

async function copy(text: string): Promise<void> {
  await navigator.clipboard.writeText(text)
  toast.success('Copied')
}
const when = dateTimeShort
const actionLabel: Record<string, string> = { create: 'Create', start: 'Start', stop: 'Stop', reboot: 'Reboot', destroy: 'Destroy', billing: 'Billing change', resize: 'Resize' }
const outcomeLabel: Record<string, string> = { requested: 'requested', succeeded: 'finished', failed: 'failed' }
</script>

<template>
  <div class="flex flex-col gap-5">
    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!machine" class="h-64 rounded-[22px]" />

    <template v-else>
      <!-- One toolbar above the tabs: Refresh, then power buttons, Resize and "More" (billing, volumes, Destroy). One line,
           scrolled sideways on phones; always a button high, so nothing below moves while actions come and go. -->
      <div class="-mx-1 flex min-h-10 items-center gap-2 overflow-x-auto px-1 py-0.5 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
        <Button variant="outline" class="mr-auto h-10 shrink-0" :disabled="refreshing" @click="refresh"><RefreshCw class="size-4" :class="refreshing ? 'animate-spin' : ''" aria-hidden="true" />Refresh</Button>
        <MachineActions v-if="canManage" :org="org" :machine="machine" variant="buttons" :attachments="volumes?.data.filter((v) => v.status === 'attached' && v.kind !== 'boot').length" @updated="updated">
          <template #buttons>
            <Button v-if="resizable" variant="outline" class="h-10 shrink-0" @click="openResize"><Maximize2 class="size-4" aria-hidden="true" />Resize</Button>
          </template>
          <template #more>
            <DropdownMenuItem v-if="canChangeBilling" @select="billingOpen = true"><Receipt class="size-4" aria-hidden="true" />Change billing…</DropdownMenuItem>
            <DropdownMenuItem as-child><RouterLink :to="{ name: 'volumes.create', query: { virtual_machine: machine.id } }"><HardDrive class="size-4" aria-hidden="true" />Add a volume</RouterLink></DropdownMenuItem>
          </template>
        </MachineActions>
      </div>

      <section v-if="initialPassword" class="flex flex-col gap-3 rounded-[22px] border border-warning bg-card p-6">
        <SectionHeader title="Administrator password" hint="Shown this once. We don't keep it, so copy it somewhere safe now." />
        <div class="flex flex-wrap items-center gap-3 rounded-xl bg-muted p-3">
          <KeyRound class="size-5 text-primary" aria-hidden="true" />
          <code class="font-mono text-lg tracking-wide">{{ initialPassword }}</code>
          <Button variant="outline" class="ml-auto h-9" @click="copy(initialPassword)"><Copy class="size-4" aria-hidden="true" />Copy</Button>
          <Button variant="ghost" class="h-9" @click="initialPassword = null">I've saved it</Button>
        </div>
      </section>

      <Alert v-if="machine.status === 'failed'" variant="destructive">
        <AlertDescription>We couldn't create this machine: {{ machine.failure_message ?? 'the cloud reported an error.' }} Nothing was charged. <RouterLink :to="{ name: 'virtual-machines.create' }" class="font-semibold underline">Try again</RouterLink></AlertDescription>
      </Alert>
      <Alert v-else-if="machine.failure_message"><AlertDescription>The last action didn't work: {{ machine.failure_message }}</AlertDescription></Alert>

      <div class="flex flex-wrap items-start gap-5">
        <!-- Who it is, how to reach it, where it runs and what it costs: the same on every tab. -->
        <aside class="min-w-0 flex-[1_1_300px] overflow-hidden rounded-[22px] border bg-card lg:max-w-[340px]">
          <div class="flex flex-col items-center gap-2.5 bg-muted px-6 py-6 text-center">
            <ImageIcon :image="machine.image" size="lg" />
            <h1 class="max-w-full truncate font-mono text-xl font-bold">{{ machine.name }}</h1>
            <StatusBadge :status="machine.status" :busy="machine.busy" />
            <!-- In the panel, not above the page, so stopping and starting never move the layout. -->
            <p v-if="machine.status === 'stopped'" class="text-[12px] text-muted-foreground">Still charged while stopped: its disk and address stay reserved. Destroy it to stop the charges.</p>
          </div>

          <div class="flex flex-col gap-5 p-5 text-sm">
            <dl v-if="!['destroyed', 'failed'].includes(machine.status)" class="flex flex-col gap-3">
              <div v-if="machine.public_ip && machine.ssh_key_name"><dt class="text-[12px] text-muted-foreground">SSH, with your key {{ machine.ssh_key_name }}</dt>
                <dd class="flex items-center gap-2"><code class="min-w-0 truncate font-mono">ssh root@{{ machine.public_ip }}</code><CopyButton :text="`ssh root@${machine.public_ip}`" label="Copy SSH command" @copy="copy" /></dd></div>
              <div><dt class="text-[12px] text-muted-foreground">Public IPv4</dt>
                <dd class="flex items-center gap-2"><span class="font-mono" :class="machine.public_ip ? '' : 'text-muted-foreground'">{{ machine.public_ip ?? (machine.public_ipv4 ? 'Assigned when ready' : 'None') }}</span><CopyButton v-if="machine.public_ip" :text="machine.public_ip" label="Copy public IP" @copy="copy" /></dd></div>
              <div><dt class="text-[12px] text-muted-foreground">Private IP</dt><dd class="font-mono">{{ machine.private_ip ?? '—' }}</dd></div>
            </dl>

            <UsageNow :org="org" :machine="machine" />

            <div class="flex flex-col gap-3 border-t pt-4">
              <div class="flex items-center gap-3">
                <span class="flex w-[30px] justify-center"><CountryFlag :code="machine.region.country_code" size="lg" /></span>
                <div class="min-w-0"><p class="text-[12px] text-muted-foreground">Region</p><p class="truncate font-semibold">{{ machine.region.name }}<template v-if="machine.region.location"> · {{ machine.region.location }}</template></p></div>
              </div>
              <div class="flex items-center gap-3">
                <span class="flex w-[30px] justify-center"><ImageIcon :image="machine.image" size="sm" /></span>
                <div class="min-w-0"><p class="text-[12px] text-muted-foreground">Image</p><p class="truncate font-semibold">{{ machine.image.name }}</p></div>
              </div>
            </div>

            <dl class="flex flex-col gap-3 border-t pt-4">
              <div><dt class="text-[12px] text-muted-foreground">Size</dt><dd class="font-medium">{{ machine.size.name }} · {{ machine.size.cpu }} vCPU · {{ memory(machine.size.memory_mb) }}</dd></div>
              <div><dt class="text-[12px] text-muted-foreground">Boot disk</dt><dd class="font-medium">{{ machine.boot_disk_gb }} GB<template v-if="!machine.boot_disk_separate"> (included with the size)</template></dd></div>
              <div v-if="machine.network"><dt class="text-[12px] text-muted-foreground">Network</dt><dd><RouterLink :to="{ name: 'networks.show', params: { network: machine.network.id } }" class="font-mono text-primary hover:underline">{{ machine.network.name }}</RouterLink></dd></div>
              <div><dt class="text-[12px] text-muted-foreground">Project</dt><dd class="font-medium">{{ machine.project.name }}</dd></div>
              <div v-if="machine.ssh_key_name"><dt class="text-[12px] text-muted-foreground">SSH key</dt><dd class="font-medium">{{ machine.ssh_key_name }}</dd></div>
              <div><dt class="text-[12px] text-muted-foreground">ID</dt><dd class="flex items-center gap-2"><code class="min-w-0 truncate font-mono text-[13px]">{{ machine.id }}</code><CopyButton :text="machine.id" label="Copy ID" @copy="copy" /></dd></div>
              <div><dt class="text-[12px] text-muted-foreground">Created</dt><dd class="font-medium">{{ dateTimeText(machine.created_at) }}</dd></div>
            </dl>

            <div class="flex items-start justify-between gap-3 rounded-2xl bg-muted px-4 py-3">
              <div>
                <p class="text-[12px] text-muted-foreground">{{ cycleLabel[machine.billing_cycle] }}</p>
                <p class="font-mono font-semibold">{{ machine.price ? `${formatMoney(machine.price.amount.amount, machine.price.amount.currency)}/${machine.price.unit}` : '—' }}</p>
              </div>
              <SpendSoFar kind="machine" :id="machine.id" compact />
            </div>
          </div>
        </aside>

        <main class="flex min-w-0 flex-[999_1_560px] flex-col gap-4">
          <nav aria-label="Machine sections" class="flex gap-1 overflow-x-auto rounded-2xl border bg-card p-1">
            <RouterLink v-for="t in tabs" :key="t.key" :to="{ name: 'virtual-machines.show', params: { virtualMachine: machine.id, tab: t.key === tabs[0]!.key ? undefined : t.key } }"
              :aria-current="tab === t.key ? 'page' : undefined" class="rounded-xl px-3.5 py-2 text-sm font-semibold whitespace-nowrap"
              :class="tab === t.key ? 'bg-accent text-accent-foreground' : 'text-muted-foreground hover:text-foreground'">{{ t.label }}</RouterLink>
          </nav>

          <MachineMetricsTab v-if="tab === 'metrics'" :org="org" :machine="machine" />

          <section v-else-if="tab === 'disks'" class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
            <SectionHeader title="Disks" :hint="machine.boot_disk_separate ? 'The boot disk goes with the machine. Volumes outlive it: destroying the machine detaches them, and they stay billed until deleted.' : 'Volumes outlive the machine: destroying it detaches them, and they stay billed until deleted.'">
              <Button v-if="canManage && !['destroyed', 'failed'].includes(machine.status)" as-child variant="outline" size="sm"><RouterLink :to="{ name: 'volumes.create', query: { virtual_machine: machine.id } }">Add a volume</RouterLink></Button>
            </SectionHeader>
            <p v-if="volumes && !volumes.data.length" class="text-sm text-muted-foreground">{{ machine.boot_disk_separate ? 'None.' : `No volumes yet. The boot disk (${machine.boot_disk_gb} GB) is included with the size.` }}</p>
            <ul class="divide-y">
              <li v-for="v in volumes?.data ?? []" :key="v.id" class="flex flex-wrap items-center gap-3 py-2.5 text-sm">
                <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-secondary text-primary"><HardDrive class="size-4" aria-hidden="true" /></span>
                <span class="min-w-0 flex-1"><span class="block truncate font-mono font-semibold">{{ v.name }}</span><span class="block text-[13px] text-muted-foreground"><template v-if="v.kind === 'boot'">Boot disk · </template>{{ v.size_gb }} GB<template v-if="v.device"> · {{ v.device }}</template></span></span>
                <StatusBadge :status="v.status" :busy="v.busy" />
                <VolumeActions v-if="canManage" :org="org" :volume="v" />
              </li>
            </ul>
          </section>

          <section v-else-if="tab === 'networking'" class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
            <SectionHeader title="Networking" hint="The machine's interface on its network, and its public address." />
            <p v-if="['destroyed', 'failed'].includes(machine.status)" class="text-sm text-muted-foreground">{{ machine.status === 'failed' ? 'No addresses: the machine was never created.' : 'Released when the machine was destroyed.' }}</p>
            <div v-else class="overflow-x-auto">
              <table class="w-full min-w-[480px] text-sm">
                <thead><tr class="text-left text-[12px] text-muted-foreground"><th class="py-2 font-semibold">Network</th><th class="font-semibold">Range</th><th class="font-semibold">Private IP</th><th class="font-semibold">Public IPv4</th></tr></thead>
                <tbody><tr class="border-t">
                  <td class="py-2.5"><RouterLink v-if="machine.network" :to="{ name: 'networks.show', params: { network: machine.network.id } }" class="font-mono text-primary hover:underline">{{ machine.network.name }}</RouterLink><span v-else class="text-muted-foreground">—</span></td>
                  <td class="font-mono">{{ machine.network?.cidr ?? '—' }}</td>
                  <td class="font-mono">{{ machine.private_ip ?? '—' }}</td>
                  <td class="font-mono" :class="machine.public_ip ? '' : 'text-muted-foreground'">{{ machine.public_ip ?? (machine.public_ipv4 ? 'Assigned when ready' : 'None') }}</td>
                </tr></tbody>
              </table>
            </div>
          </section>

          <section v-else-if="tab === 'billing'" class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
            <SectionHeader title="Billing" hint="CloudBill's price for your account, before tax.">
              <span class="rounded-full bg-secondary px-3 py-1.5 text-[13px] font-semibold text-secondary-foreground">{{ cycleLabel[machine.billing_cycle] }}</span>
            </SectionHeader>
            <template v-if="machine.price">
              <p><span class="font-mono text-2xl font-bold">{{ formatMoney(machine.price.amount.amount, machine.price.amount.currency) }}</span><span class="text-muted-foreground">/{{ machine.price.unit }}</span></p>
              <p v-if="machine.price.monthly && machine.billing_cycle === 'hourly'" class="text-[13px] text-muted-foreground">≈ {{ formatMoney(machine.price.monthly.amount, machine.price.monthly.currency) }} for a month of use.</p>
              <p v-if="machine.public_ipv4 || machine.licence_name || machine.boot_disk_separate" class="text-[13px] text-muted-foreground">Plus {{ [machine.public_ipv4 ? 'the public IPv4 address' : null, machine.licence_name, machine.boot_disk_separate ? 'its disks (billed per GB)' : null].filter(Boolean).join(' and ') }}.</p>
            </template>
            <p v-else class="text-sm text-muted-foreground">{{ ['destroyed', 'failed'].includes(machine.status) ? 'No longer charged.' : 'Not available right now.' }}</p>
            <p v-if="machine.billing_change_pending" class="text-[13px] text-warning-foreground">A billing change is being finished.</p>
            <Button v-if="canChangeBilling" variant="outline" class="h-9 self-start" @click="billingOpen = true">Change billing</Button>
            <p v-if="machine.running_since" class="text-[13px] text-muted-foreground">Billed since {{ when(machine.running_since) }}<template v-if="machine.destroyed_at"> until {{ when(machine.destroyed_at) }}</template>.</p>
            <SpendSoFar kind="machine" :id="machine.id" />
          </section>

          <section v-else class="rounded-[22px] border bg-card p-6">
            <SectionHeader title="Activity" hint="Everything done to this machine, newest first." />
            <ol class="mt-4 flex flex-col gap-3">
              <li v-for="(e, i) in machine.events ?? []" :key="i" class="flex flex-wrap items-baseline gap-x-3 text-sm">
                <span class="w-32 shrink-0 font-mono text-[13px] text-muted-foreground">{{ when(e.at) }}</span>
                <span :class="e.outcome === 'failed' ? 'text-destructive' : ''">{{ actionLabel[e.action] ?? e.action }} {{ outcomeLabel[e.outcome] ?? e.outcome }}<template v-if="e.message">: {{ e.message }}</template></span>
                <span v-if="e.user" class="text-muted-foreground">· {{ e.user }}</span>
              </li>
            </ol>
          </section>
        </main>
      </div>

      <Dialog v-model:open="billingOpen">
        <DialogContent class="sm:max-w-lg">
          <DialogHeader>
            <DialogTitle>Change billing for {{ machine.name }}</DialogTitle>
            <DialogDescription>The change starts now. Time already paid for in advance is credited back; a new month or year is charged from today.</DialogDescription>
          </DialogHeader>
          <div role="radiogroup" aria-label="Billing" class="grid gap-2">
            <button
              v-for="c in (['hourly', 'monthly', 'annual'] as const).filter((x) => sizePrices?.[x])"
              :key="c"
              type="button"
              role="radio"
              :aria-checked="newCycle === c"
              class="flex items-center gap-3 rounded-xl border p-3 text-left"
              :class="newCycle === c ? 'border-primary bg-accent ring-1 ring-primary' : 'hover:bg-muted'"
              @click="newCycle = c"
            >
              <span class="font-semibold">{{ cycleLabel[c] }}</span>
              <span v-if="c === machine.billing_cycle" class="text-[13px] text-muted-foreground">current</span>
              <span class="ml-auto font-mono">{{ formatMoney(sizePrices![c]!.amount.amount, sizePrices![c]!.amount.currency) }}/{{ unitShort[sizePrices![c]!.unit] }}</span>
            </button>
          </div>
          <p v-if="newCycle !== machine.billing_cycle && billingEstimate?.total" class="text-sm">
            {{ newCycle === 'hourly' ? 'About a month' : newCycle === 'monthly' ? 'First month, charged now' : 'First year, charged now' }}:
            <span class="font-mono font-semibold">{{ formatMoney(billingEstimate.total.amount, billingEstimate.total.currency) }}</span> plus tax.
          </p>
          <p v-if="billingEstimate?.wallet_covers === false" class="text-sm font-medium text-destructive">Your wallet doesn't cover this. <RouterLink :to="{ name: 'add-funds' }" class="underline">Add funds</RouterLink> first.</p>
          <p v-if="billingError" class="text-sm font-medium text-destructive">{{ billingError }}</p>
          <DialogFooter>
            <Button type="button" variant="outline" @click="billingOpen = false">Cancel</Button>
            <Button :disabled="changing || newCycle === machine.billing_cycle || billingEstimate?.wallet_covers === false" @click="changeBilling">Change billing</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
      <Dialog v-model:open="resizeOpen">
        <DialogContent class="sm:max-w-lg">
          <DialogHeader>
            <DialogTitle>Resize {{ machine.name }}</DialogTitle>
            <DialogDescription>Change its CPU and memory, bigger or smaller. Its disks stay as they are. Billing moves to the new size's price.</DialogDescription>
          </DialogHeader>
          <Alert v-if="machine.status !== 'stopped'"><AlertDescription>Stop the machine first: its size changes while it is stopped.</AlertDescription></Alert>
          <div role="radiogroup" aria-label="New size" class="grid gap-2">
            <button v-for="s in resizeChoices" :key="s.id" type="button" role="radio" :aria-checked="resizeTo === s.id" :disabled="s.id === machine.size.id"
              class="flex items-center gap-3 rounded-xl border p-3 text-left text-sm disabled:opacity-50" :class="resizeTo === s.id ? 'border-primary bg-accent ring-1 ring-primary' : 'hover:bg-muted'" @click="resizeTo = s.id">
              <span class="font-semibold">{{ s.name }}</span><span class="font-mono text-muted-foreground">{{ s.cpu }} vCPU · {{ memory(s.memory_mb) }}</span>
              <span v-if="s.id === machine.size.id" class="text-[12px] text-muted-foreground">current</span>
              <span class="ml-auto font-mono">{{ s.prices[machine.billing_cycle] ? `${formatMoney(s.prices[machine.billing_cycle]!.amount.amount, s.prices[machine.billing_cycle]!.amount.currency)}/${unitShort[s.prices[machine.billing_cycle]!.unit]}` : '' }}</span>
            </button>
          </div>
          <p v-if="resizeError" class="text-sm text-destructive">{{ resizeError }}</p>
          <DialogFooter>
            <Button variant="outline" @click="resizeOpen = false">Cancel</Button>
            <Button :disabled="resizing || !resizeTo || machine.status !== 'stopped'" @click="resize">{{ resizing ? 'Resizing…' : 'Resize' }}</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </template>
  </div>
</template>
