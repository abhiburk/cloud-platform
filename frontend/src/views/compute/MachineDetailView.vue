<script setup lang="ts">
import NoticeBox from '@/components/layout/NoticeBox.vue'
import SectionTabs from '@/components/layout/SectionTabs.vue'
import CustomSizePicker from '@/components/compute/CustomSizePicker.vue'
import { dateText, dateTimeShort, dateTimeText } from '@/lib/dates'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Camera, Copy, HardDrive, KeyRound, Maximize2, PenLine, Receipt, RotateCcw, Waypoints, ShieldCheck } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { toast } from 'vue-sonner'

import CountryFlag from '@/components/catalog/CountryFlag.vue'
import ImageIcon from '@/components/catalog/ImageIcon.vue'
import CopyButton from '@/components/compute/CopyButton.vue'
import MachineActions from '@/components/compute/MachineActions.vue'
import MachineAffinityDialog from '@/components/compute/MachineAffinityDialog.vue'
import MachineSecurityGroupsDialog from '@/components/compute/MachineSecurityGroupsDialog.vue'
import MachineNicsPanel from '@/components/compute/MachineNicsPanel.vue'
import MachineSchedulesPanel from '@/components/compute/MachineSchedulesPanel.vue'
import MachineSettingsPanel from '@/components/compute/MachineSettingsPanel.vue'
import MachineReinstallDialog from '@/components/compute/MachineReinstallDialog.vue'
import MachineRenameDialog from '@/components/compute/MachineRenameDialog.vue'
import MachineSshKeyDialog from '@/components/compute/MachineSshKeyDialog.vue'
import TakeSnapshotDialog from '@/components/storage/TakeSnapshotDialog.vue'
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
import AppTile from '@/components/marketplace/AppTile.vue'
import MachineAddonsPanel from '@/components/compute/MachineAddonsPanel.vue'
import FirewallPanel from '@/components/network/FirewallPanel.vue'
import MachineIsoCard from '@/components/compute/MachineIsoCard.vue'
import MachineBackupsPanel from '@/components/compute/MachineBackupsPanel.vue'
import RefreshButton from '@/components/layout/RefreshButton.vue'
import { errorMessage, fieldErrors } from '@/lib/api'
import { computeApi, cycleLabel, cycleUnit, earlyTerminationText, paidMonthlyLabel, memory, storageApi, unitShort, type BillingCycle, type CyclePrices, type Machine, type MachineApp } from '@/lib/compute'
import { formatMoney, type Money } from '@/lib/onboarding'
import { billingApi, useSpend, useAccountStatus } from '@/lib/billing'
import { addAmounts } from '@/lib/money'
import { useAuth } from '@/stores/auth'
import { startTask } from '@/lib/tasks'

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
// Plans available in the machine's region (a compute offering there; docs/ADMIN_PLAN.md S3a).
const resizeChoices = computed(() => (catalog.value?.sizes ?? []).filter((s) => s.disk_gb === 0 && s.prices[machine.value?.billing_cycle ?? 'hourly'] && s.region_ids.includes(machine.value?.region.id ?? '')))
function openResize(): void {
  resizeTo.value = ''; resizeError.value = ''; resizeOpen.value = true
  resizeCpu.value = machine.value?.size.cpu ?? 1; resizeMemoryGb.value = Math.max(1, Math.round((machine.value?.size.memory_mb ?? 1024) / 1024))
}
// A custom plan (docs/CUSTOM_COMPUTE.md): the new vCPU and memory, starting from the machine's own.
const resizeCpu = ref(1)
const resizeMemoryGb = ref(1)
const resizePlan = computed(() => resizeChoices.value.find((s) => s.id === resizeTo.value))
// Unchanged: the same fixed plan, or the same custom plan with the same values.
const resizeSame = computed(() => resizeTo.value === machine.value?.size.id && (!resizePlan.value?.custom
  || (resizeCpu.value === machine.value?.size.cpu && resizeMemoryGb.value * 1024 === machine.value?.size.memory_mb)))
// Paid monthly for a year: what the chosen size does to the instalments (CloudBill's preview), or that it waits for the year's end.
const { data: resizePreview, isFetching: previewing } = useQuery({
  queryKey: computed(() => ['resize-preview', org.value, id.value, resizeTo.value]),
  queryFn: () => computeApi.resizePreview(org.value, id.value, resizeTo.value),
  enabled: computed(() => resizeOpen.value && !!resizeTo.value && !!machine.value?.paid_monthly && resizeTo.value !== machine.value?.size.id),
})
const resizeLater = computed(() => resizePreview.value?.committed === true && resizePreview.value.allowed_now === false)
// Now → after for the instalment and the year, with the change (exact: worked in paise, never floats).
const cents = (amount: string) => { const [whole = '0', frac = ''] = amount.replace('-', '').split('.'); const v = BigInt(whole) * 100n + BigInt((frac + '00').slice(0, 2)); return amount.startsWith('-') ? -v : v }
function change(before: Money, after: Money): string | null {
  const d = cents(after.amount) - cents(before.amount)
  if (d === 0n) return null
  const abs = d < 0n ? -d : d
  return `${d > 0n ? '+' : '−'}${formatMoney(`${abs / 100n}.${String(abs % 100n).padStart(2, '0')}`, after.currency)}`
}
const previewRows = computed(() => {
  const p = resizePreview.value
  if (!p?.before?.instalment || !p.after?.instalment) return []
  const rows = [{ label: 'Monthly instalment', before: p.before.instalment, after: p.after.instalment }]
  if (p.before.total && p.after.total) rows.push({ label: 'This year', before: p.before.total, after: p.after.total })
  return rows.map((r) => ({ ...r, change: change(r.before, r.after) }))
})
async function resize(): Promise<void> {
  resizing.value = true
  resizeError.value = ''
  try {
    updated(await computeApi.resize(org.value, id.value, resizeTo.value, resizeLater.value ? 'term_end' : 'now', resizePlan.value?.custom ? { cpu: resizeCpu.value, memory_gb: resizeMemoryGb.value } : undefined))
    resizeOpen.value = false
    if (resizeLater.value) toast.success('Scheduled for the end of the year', { description: 'It will be stopped, resized and started again.' })
    else startTask(`Resizing ${machine.value?.name ?? 'the machine'}`)
  } catch (e) {
    resizeError.value = fieldErrors(e)?.size_id ?? fieldErrors(e)?.cpu ?? fieldErrors(e)?.memory_gb ?? errorMessage(e)
  } finally {
    resizing.value = false
  }
}
const resizing = ref(false)
async function cancelResize(): Promise<void> {
  try {
    updated(await computeApi.cancelScheduledResize(org.value, id.value))
    toast.success('It keeps its size')
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
// Refresh: the machine (its status from the provider), its disks and its metrics.
const refresh = () => Promise.all([
  queries.invalidateQueries({ queryKey: ['machine', org.value, id.value] }),
  queries.invalidateQueries({ queryKey: ['volumes', org.value, id.value] }),
  queries.invalidateQueries({ queryKey: ['machine-metrics', org.value, id.value] }),
])
const resizable = computed(() => canManage.value && !!machine.value?.boot_disk_separate && ['running', 'stopped'].includes(machine.value.status))
const canChangeBilling = computed(() => canManage.value && ['running', 'stopped'].includes(machine.value?.status ?? '') && (sizePrices.value ? Object.values(sizePrices.value).filter(Boolean).length > 1 : false))

// What it costs: the machine's own price and spend (address and licence included), then each of its disks.
const { data: spend } = useSpend(computed(() => auth.organization?.id), computed(() => auth.can('billing.view')))
const spentOn = (kind: 'machine' | 'volume', rid: string) => spend.value?.resources.find((r) => r.kind === kind && r.id === rid)
const money = (amount: string) => formatMoney(amount, spend.value?.currency ?? machine.value?.price?.amount.currency ?? 'INR')
const rateText = (p: { amount: { amount: string; currency: string }; unit: string } | null | undefined, suffix = '') => (p ? `${formatMoney(p.amount.amount, p.amount.currency)}/${unitShort(p.unit) ?? p.unit}${suffix}` : '—')
const cyclePrice = (prices: CyclePrices | undefined) => prices?.[machine.value!.billing_cycle] ?? prices?.monthly ?? null
// On a fixed term, CloudBill's terms hold the exact price of each part's next term (the catalog may no longer sell it).
const { data: terms } = useQuery({
  queryKey: computed(() => ['billing-terms', org.value]),
  queryFn: () => billingApi.terms(org.value),
  enabled: computed(() => auth.can('billing.view') && !!machine.value && machine.value.billing_cycle !== 'hourly'),
})
// A year paid monthly while it runs (CloudBill's commitment): instalments, the rules, what leaving now costs.
const commitment = computed(() => terms.value?.find((t) => t.key === `machine:${id.value}`)?.commitment ?? null)
const billingLabel = (m: Machine) => (m.paid_monthly ? paidMonthlyLabel(m.billing_cycle) : cycleLabel(m.billing_cycle))
const termPrice = (key: string, part: string, unit: string) => {
  const found = terms.value?.find((t) => t.key === key)?.parts.find((x) => x.part === part)
  const p = found?.next_amount
  // Each part's own cycle: an IPv4 without a yearly price renews monthly on a yearly machine.
  return p ? `${formatMoney(p.amount, p.currency)}/${found?.cycle ? unitShort(cycleUnit(found.cycle)) : unit}` : null
}
const costRows = computed(() => {
  const m = machine.value
  if (!m) return []
  const unit = m.billing_cycle === 'hourly' ? 'mo' : unitShort(cycleUnit(m.billing_cycle))
  const own = spentOn('machine', m.id)
  const part = (name: string) => { const p = own?.parts.find((x) => x.part === name); return p ? money(p.amount) : (spend.value ? money('0.00') : null) }
  const licence = catalog.value?.images.find((i) => i.name === m.image.name)?.licence
  const rows: { key: string; item: string; note?: string; rate: string; spent: string | null; amount?: string }[] = [
    { key: 'machine', item: `Machine · ${m.size.name}`, note: `${m.size.cpu} vCPU · ${memory(m.size.memory_mb)}`, rate: rateText(m.price), spent: part('machine') },
  ]
  if (m.public_ipv4) rows.push({ key: 'ip', item: 'Public IPv4', note: m.public_ip ?? undefined, rate: termPrice(`machine:${m.id}`, 'public_ipv4', unit) ?? rateText(cyclePrice(catalog.value?.extras.find((e) => e.code === 'public_ipv4')?.prices)), spent: part('public_ipv4') })
  if (m.licence_name) rows.push({ key: 'licence', item: m.licence_name, rate: termPrice(`machine:${m.id}`, 'licence', unit) ?? rateText(cyclePrice(licence?.prices), licence?.per === 'vcpu' ? ` per vCPU × ${m.size.cpu}` : ''), spent: part('licence') })
  for (const v of [...(volumes.value?.data ?? [])].sort((a, b) => Number(b.kind === 'boot') - Number(a.kind === 'boot'))) {
    const s = spentOn('volume', v.id)
    rows.push({ key: v.id, item: v.kind === 'boot' ? 'Boot disk' : `Volume ${v.name}`, note: `${v.size_gb} GB`, rate: rateText(v.price), spent: s ? money(s.amount.amount) : (spend.value ? money('0.00') : null) })
  }
  // Its add-ons (docs/ADDONS.md): billed with it, monthly on an hourly machine; one not set up yet costs nothing.
  for (const a of m.addons ?? []) {
    const offer = catalog.value?.addons.find((o) => o.code === a.code)
    const units = a.per === 'vcpu' ? m.size.cpu : a.per === 'gb' ? m.boot_disk_gb : 1
    const price = m.paid_monthly ? offer?.prices.monthly : cyclePrice(offer?.prices)
    rows.push({ key: `addon:${a.id}`, item: a.name, note: a.status === 'pending' ? 'Add-on · being set up, not billed yet' : 'Add-on',
      rate: rateText(price, units > 1 ? ` × ${units} ${a.per === 'vcpu' ? 'vCPU' : 'GB'}` : ''), spent: a.status === 'pending' ? null : part(`addon:${a.id}`) })
  }
  return rows
})
// Added as exact decimals, never floats.
const grandTotal = computed(() => {
  const m = machine.value
  if (!m || !spend.value) return '—'
  const amounts = [spentOn('machine', m.id)?.amount.amount, ...(volumes.value?.data ?? []).map((v) => spentOn('volume', v.id)?.amount.amount)].filter((a): a is string => !!a)
  return money(addAmounts(amounts))
})

const tabs = [{ key: 'metrics', label: 'Metrics' }, { key: 'disks', label: 'Disks' }, { key: 'networking', label: 'Networking' }, { key: 'backups', label: 'Backups' }, { key: 'schedules', label: 'Schedules' }, { key: 'settings', label: 'Settings' }, { key: 'addons', label: 'Add-ons' }, { key: 'billing', label: 'Billing' }, { key: 'activity', label: 'Activity' }] as const
const tab = computed(() => tabs.find((t) => t.key === route.params.tab)?.key ?? tabs[0].key)
const billingOpen = ref(false)
const renameOpen = ref(false)
const keyOpen = ref(false)
const reinstallOpen = ref(false)
const affinityOpen = ref(false)
const securityGroupsOpen = ref(false)
const snapshotting = ref<'machine' | 'volume' | null>(null)
// The billing choices: each cycle the size is priced for, and "<cycle>+monthly" for a long term paid monthly (where offered).
type Choice = string
const MONTHLY = '+monthly'
const choice = ref<Choice>('hourly')
const currentChoice = computed<Choice>(() => (machine.value?.paid_monthly ? machine.value.billing_cycle + MONTHLY : machine.value?.billing_cycle ?? 'hourly'))
const newCycle = computed<BillingCycle>(() => choice.value.replace(MONTHLY, ''))
const newPaid = computed(() => choice.value.endsWith(MONTHLY))
const sizeRules = computed(() => catalog.value?.sizes.find((x) => x.id === machine.value?.size.id)?.paid_monthly ?? null)
const choices = computed(() => {
  const list: Choice[] = []
  for (const [c, p] of Object.entries(sizePrices.value ?? {})) {
    if (!p) continue
    // During a term paid monthly the change waits for its end, and a long term upfront can't be scheduled from it.
    if (!commitment.value || c === 'hourly' || c === 'monthly') list.push(c)
    if (sizeRules.value?.[c]) list.push(c + MONTHLY)
  }
  return list
})
const choiceLabel = (c: Choice) => (c.endsWith(MONTHLY) ? paidMonthlyLabel(c.replace(MONTHLY, '')) : cycleLabel(c))
const choicePrice = (c: Choice) => sizePrices.value?.[c.replace(MONTHLY, '')]
const billingError = ref('')
watch(billingOpen, (open) => { if (open && machine.value) { choice.value = currentChoice.value; billingError.value = '' } })
const { data: billingEstimate } = useQuery({
  queryKey: computed(() => ['machine-estimate', org.value, machine.value?.size.id, machine.value?.size.cpu, machine.value?.size.memory_mb, machine.value?.public_ipv4, newCycle.value, newPaid.value, machine.value?.image.id]),
  queryFn: () => computeApi.estimate(org.value, { size_id: machine.value!.size.id, ...(machine.value!.size.custom ? { cpu: machine.value!.size.cpu, memory_gb: Math.round(machine.value!.size.memory_mb / 1024) } : {}), image_id: machine.value!.image.id, public_ipv4: machine.value!.public_ipv4, billing_cycle: newCycle.value, paid_monthly: newPaid.value }),
  enabled: computed(() => billingOpen.value && !!machine.value && choice.value !== currentChoice.value),
})
const changing = ref(false)
// On a term: change now (unused time credited) or when it ends (used in full, the next term not charged).
const timing = ref<'now' | 'term_end'>('term_end')
async function keepRenewing(): Promise<void> {
  try {
    updated(await computeApi.cancelBillingSwitch(org.value, id.value))
    queries.invalidateQueries({ queryKey: ['billing-terms', org.value] })
    toast.success('It keeps renewing')
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
async function changeBilling(): Promise<void> {
  changing.value = true
  billingError.value = ''
  try {
    // Starting to pay monthly happens now; leaving a year paid monthly only when it ends.
    const termEnd = !!commitment.value || (timing.value === 'term_end' && machine.value?.billing_cycle !== 'hourly' && !newPaid.value)
    updated(await computeApi.changeBilling(org.value, id.value, newCycle.value, termEnd ? 'term_end' : 'now', newPaid.value))
    queries.invalidateQueries({ queryKey: ['billing-balance', org.value] })
    queries.invalidateQueries({ queryKey: ['billing-terms', org.value] })
    billingOpen.value = false
    toast.success(termEnd ? `${choiceLabel(choice.value)} from the end of the term` : `Billing changed to ${choiceLabel(choice.value).toLowerCase()}`)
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
const actionLabel: Record<string, string> = { create: 'Create', start: 'Start', stop: 'Stop', reboot: 'Reboot', destroy: 'Destroy', billing: 'Billing change', resize: 'Resize', reset_password: 'Password reset',
  reset_ssh_key: 'SSH key reset', reinstall: 'Reinstall', rename: 'Rename', console: 'Console opened', settings: 'Settings', set_affinity: 'Affinity groups', security_groups: 'Security groups', schedule: 'Scheduled action',
  schedule_add: 'Schedule added', schedule_remove: 'Schedule deleted', add_nic: 'Network added', remove_nic: 'Network removed', default_nic: 'Default network',
  iso_attach: 'ISO attached', iso_detach: 'ISO detached', backups_on: 'Backups on', backups_off: 'Backups off', backup: 'Backup', backup_restore: 'Backup restore', backup_volume: 'Volume restored from a backup', backup_delete: 'Backup deleted',
  snapshot: 'Snapshot', snapshot_revert: 'Snapshot revert', snapshot_delete: 'Snapshot deleted', addon_add: 'Add-on added', addon_remove: 'Add-on removed',
  volume_attach: 'Volume attach', volume_detach: 'Volume detach' }
const outcomeLabel: Record<string, string> = { requested: 'requested', succeeded: 'finished', failed: 'failed' }
const { blocked } = useAccountStatus()   // restricted or suspended: resizing is refused
// Sign-in details from the image's template: user, port (only shown when not the usual one).
const sshCommand = computed(() => machine.value ? `ssh ${machine.value.image.access.port === 22 ? '' : `-p ${machine.value.image.access.port} `}${machine.value.image.access.username}@${machine.value.public_ip}` : '')
const rdpAddress = computed(() => machine.value ? `${machine.value.public_ip}${machine.value.image.access.port === 3389 ? '' : `:${machine.value.image.access.port}`}` : '')
// The marketplace app it was made from (its own page carries it in full) and its after-install steps, one per line.
const machineApp = computed(() => (machine.value?.app && 'slug' in machine.value.app ? (machine.value.app as MachineApp) : null))
const appSteps = computed(() => (machineApp.value?.after_install ?? '').split('\n').map((l) => l.trim()).filter(Boolean))
const timeText = (iso: string) => new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })
</script>

<template>
  <div class="flex flex-col gap-5">
    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!machine" class="h-64 rounded-[22px]" />

    <template v-else>
      <!-- One toolbar above the tabs, on the right: Refresh first, then power buttons, Resize and "More" (billing, volumes, Destroy). One line,
           scrolled sideways on phones; always a button high, so nothing below moves while actions come and go. -->
      <div class="-mx-1 flex min-h-10 items-center gap-2 overflow-x-auto px-1 py-0.5 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
        <RefreshButton class="ml-auto" :refresh="refresh" />
        <MachineActions v-if="canManage" :org="org" :machine="machine" variant="buttons" :attachments="volumes?.data.filter((v) => v.status === 'attached' && v.kind !== 'boot').length" @updated="updated">
          <template #buttons>
            <Button v-if="resizable" variant="outline" class="shrink-0 bg-card shadow-none" :disabled="blocked" @click="openResize"><Maximize2 class="size-4" aria-hidden="true" />Resize</Button>
          </template>
          <template #more>
            <DropdownMenuItem v-if="['running', 'stopped'].includes(machine.status)" @select="renameOpen = true"><PenLine class="size-4" aria-hidden="true" />Edit name…</DropdownMenuItem>
            <DropdownMenuItem v-if="['running', 'stopped'].includes(machine.status)" @select="reinstallOpen = true"><RotateCcw class="size-4" aria-hidden="true" />Reinstall…</DropdownMenuItem>
            <DropdownMenuItem v-if="['running', 'stopped'].includes(machine.status)" :disabled="!machine.security_groups_enabled || machine.status !== 'stopped'" @select="securityGroupsOpen = true">
              <ShieldCheck class="size-4" aria-hidden="true" /><span>Change security groups…<span v-if="!machine.security_groups_enabled" class="block text-xs text-muted-foreground">Its network uses a firewall instead</span><span v-else-if="machine.status !== 'stopped'" class="block text-xs text-muted-foreground">Stop the machine first</span></span>
            </DropdownMenuItem>
            <DropdownMenuItem v-if="['running', 'stopped'].includes(machine.status)" :disabled="machine.status !== 'stopped'" @select="affinityOpen = true">
              <Waypoints class="size-4" aria-hidden="true" /><span>Change affinity…<span v-if="machine.status !== 'stopped'" class="block text-xs text-muted-foreground">Stop the machine first</span></span>
            </DropdownMenuItem>
            <DropdownMenuItem v-if="machine.image.access.ssh_key_resettable && ['running', 'stopped'].includes(machine.status)" :disabled="machine.status !== 'stopped'" @select="keyOpen = true">
              <KeyRound class="size-4" aria-hidden="true" /><span>Reset SSH key…<span v-if="machine.status !== 'stopped'" class="block text-xs text-muted-foreground">Stop the machine first</span></span>
            </DropdownMenuItem>
            <DropdownMenuItem v-if="canChangeBilling" @select="billingOpen = true"><Receipt class="size-4" aria-hidden="true" />Change billing…</DropdownMenuItem>
            <DropdownMenuItem as-child><RouterLink :to="{ name: 'volumes.create', query: { virtual_machine: machine.id } }"><HardDrive class="size-4" aria-hidden="true" />Add a volume</RouterLink></DropdownMenuItem>
            <template v-if="['running', 'stopped'].includes(machine.status)">
              <DropdownMenuItem @select="snapshotting = 'machine'"><Camera class="size-4" aria-hidden="true" />Snapshot machine…</DropdownMenuItem>
              <DropdownMenuItem @select="snapshotting = 'volume'"><HardDrive class="size-4" aria-hidden="true" />Snapshot a disk…</DropdownMenuItem>
              <DropdownMenuItem as-child><RouterLink :to="{ name: 'snapshots.index', query: { of: machine.id, name: machine.name } }"><Camera class="size-4" aria-hidden="true" />Its snapshots</RouterLink></DropdownMenuItem>
            </template>
          </template>
        </MachineActions>
      </div>

      <section v-if="initialPassword" class="flex flex-col gap-3 rounded-[22px] border border-warning bg-card p-6">
        <SectionHeader :title="`Password for ${machine.image.access.username}`" hint="Shown this once. We don't keep it, so copy it somewhere safe now." />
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
            <h1 class="max-w-full text-xl font-bold break-all" :class="machine.display_name ? 'break-words' : 'font-mono'">{{ machine.display_name ?? machine.name }}</h1>
            <p v-if="machine.display_name" class="-mt-2 max-w-full font-mono text-[13px] break-all text-muted-foreground" title="Hostname">{{ machine.name }}</p>
            <StatusBadge :status="machine.status" :busy="machine.busy" />
            <!-- In the panel, not above the page, so stopping and starting never move the layout. -->
            <NoticeBox v-if="machine.status === 'stopped'" size="sm" class="text-left">Still charged while stopped: its disk and address stay reserved. Destroy it to stop the charges.</NoticeBox>
          </div>

          <div class="flex flex-col gap-5 p-5 text-sm">
            <!-- Each part titled the same way; labels small and grey, values in the same weight. -->
            <section v-if="!['destroyed', 'failed'].includes(machine.status)" aria-labelledby="connect" class="flex flex-col gap-3">
              <h2 id="connect" class="text-[12px] font-bold tracking-wider text-muted-foreground uppercase">Connect</h2>
              <dl class="flex flex-col gap-3">
                <div v-if="machine.public_ip && machine.image.access.protocol === 'ssh' && (machine.ssh_key_name || machine.image.access.password)">
                  <dt class="text-[12px] text-muted-foreground">SSH, {{ machine.ssh_key_name ? `with your key ${machine.ssh_key_name}` : 'with the password' }}</dt>
                  <dd class="flex items-center gap-2"><code class="min-w-0 truncate font-mono font-medium">{{ sshCommand }}</code><CopyButton :text="sshCommand" label="Copy SSH command" @copy="copy" /></dd></div>
                <div v-if="machine.public_ip && machine.image.access.protocol === 'rdp'"><dt class="text-[12px] text-muted-foreground">Remote Desktop, as {{ machine.image.access.username }}</dt>
                  <dd class="flex items-center gap-2"><code class="min-w-0 truncate font-mono font-medium">{{ rdpAddress }}</code><CopyButton :text="rdpAddress" label="Copy address" @copy="copy" /></dd></div>
                <div><dt class="text-[12px] text-muted-foreground">Public IPv4</dt>
                  <dd class="flex items-center gap-2"><RouterLink v-if="machine.public_ip && machine.public_ip_id" :to="{ name: 'public-ips.show', params: { publicIp: machine.public_ip_id } }" class="font-mono font-medium text-primary hover:underline">{{ machine.public_ip }}</RouterLink>
                    <span v-else class="font-mono font-medium" :class="machine.public_ip ? '' : 'text-muted-foreground'">{{ machine.public_ip ?? (machine.public_ipv4 ? 'Assigned when ready' : 'None') }}</span><CopyButton v-if="machine.public_ip" :text="machine.public_ip" label="Copy public IP" @copy="copy" /></dd></div>
                <div><dt class="text-[12px] text-muted-foreground">Private IP</dt><dd class="font-mono font-medium">{{ machine.private_ip ?? '—' }}</dd></div>
              </dl>
            </section>

            <UsageNow :org="org" :machine="machine" />

            <section aria-labelledby="details" class="flex flex-col gap-3 border-t pt-4">
              <h2 id="details" class="text-[12px] font-bold tracking-wider text-muted-foreground uppercase">Details</h2>
              <div class="flex items-center gap-3">
                <CountryFlag :code="machine.region.country_code" size="lg" />
                <div class="min-w-0"><p class="text-[12px] text-muted-foreground">Region</p><p class="truncate font-medium">{{ machine.region.name }}<template v-if="machine.region.location"> · {{ machine.region.location }}</template></p></div>
              </div>
              <div class="flex items-center gap-3">
                <span class="flex w-[30px] justify-center"><ImageIcon :image="machine.image" size="sm" /></span>
                <div class="min-w-0"><p class="text-[12px] text-muted-foreground">Image</p><p class="truncate font-medium">{{ machine.image.name }}</p></div>
              </div>
              <dl class="flex flex-col gap-3">
                <div><dt class="text-[12px] text-muted-foreground">Name</dt><dd class="font-mono font-medium break-all">{{ machine.name }}</dd></div>
                <div v-if="machine.display_name"><dt class="text-[12px] text-muted-foreground">Display name</dt><dd class="font-medium break-words">{{ machine.display_name }}</dd></div>
                <div class="grid grid-cols-2 gap-3">
                  <div><dt class="text-[12px] text-muted-foreground">CPU</dt><dd class="font-medium">{{ machine.size.cpu }} vCPU</dd></div>
                  <div><dt class="text-[12px] text-muted-foreground">Memory</dt><dd class="font-medium">{{ memory(machine.size.memory_mb) }}</dd></div>
                </div>
                <div><dt class="text-[12px] text-muted-foreground">Size</dt><dd class="font-medium">{{ machine.size.name }}</dd></div>
                <div><dt class="text-[12px] text-muted-foreground">Boot disk</dt><dd class="font-medium">{{ machine.boot_disk_gb }} GB<template v-if="!machine.boot_disk_separate"> (included with the size)</template></dd></div>
                <div v-if="machine.network"><dt class="text-[12px] text-muted-foreground">Network</dt><dd><RouterLink :to="{ name: 'networks.show', params: { network: machine.network.id } }" class="font-mono font-medium text-primary hover:underline">{{ machine.network.name }}</RouterLink></dd></div>
                <div><dt class="text-[12px] text-muted-foreground">Project</dt><dd><RouterLink :to="{ name: 'projects.show', params: { project: machine.project.id } }" class="font-medium text-primary hover:underline">{{ machine.project.name }}</RouterLink></dd></div>
                <div v-if="machine.ssh_key_name"><dt class="text-[12px] text-muted-foreground">SSH key</dt><dd><RouterLink :to="{ name: 'ssh-keys.index' }" class="font-medium text-primary hover:underline">{{ machine.ssh_key_name }}</RouterLink></dd></div>
                <div v-if="machine.security_groups_enabled"><dt class="text-[12px] text-muted-foreground">Security groups</dt><dd class="flex flex-wrap gap-x-2"><RouterLink v-for="g in machine.security_groups" :key="g.id" :to="{ name: 'security-groups.show', params: { securityGroup: g.id } }" class="font-medium text-primary hover:underline">{{ g.name }}</RouterLink><span v-if="!machine.security_groups.length">The default group</span></dd></div>
                <div v-if="machine.affinity_groups.length"><dt class="text-[12px] text-muted-foreground">Affinity groups</dt><dd class="flex flex-wrap gap-x-2"><RouterLink v-for="g in machine.affinity_groups" :key="g.id" :to="{ name: 'affinity-groups.index' }" class="font-medium text-primary hover:underline" :title="g.type_label">{{ g.name }}</RouterLink></dd></div>
                <div><dt class="text-[12px] text-muted-foreground">ID</dt><dd class="flex items-center gap-2"><code class="min-w-0 truncate font-mono text-[13px] font-medium">{{ machine.id }}</code><CopyButton :text="machine.id" label="Copy ID" @copy="copy" /></dd></div>
                <div><dt class="text-[12px] text-muted-foreground">Created</dt><dd class="font-medium">{{ dateTimeText(machine.created_at) }}</dd></div>
              </dl>
            </section>

            <section aria-labelledby="cost" class="flex flex-col gap-3 border-t pt-4">
              <h2 id="cost" class="text-[12px] font-bold tracking-wider text-muted-foreground uppercase">Cost</h2>
              <dl class="flex flex-col gap-3">
                <div><dt class="text-[12px] text-muted-foreground">Machine, {{ billingLabel(machine).toLowerCase() }}</dt><dd class="font-mono font-medium">{{ rateText(machine.price) }}</dd></div>
                <div v-if="spend"><dt class="text-[12px] text-muted-foreground">All parts, since last invoice</dt><dd class="font-mono font-medium">{{ grandTotal }}</dd></div>
              </dl>
              <p class="text-[12px] text-muted-foreground">Before tax, with its address, licence and disks. Each part: <RouterLink :to="{ name: 'virtual-machines.show', params: { virtualMachine: machine.id, tab: 'billing' } }" class="font-semibold text-primary hover:underline">Billing</RouterLink>.</p>
            </section>
          </div>
        </aside>

        <main class="flex min-w-0 flex-[999_1_560px] flex-col gap-4">
          <SectionTabs :model-value="tab" label="Machine sections"
            :options="tabs.map((t) => ({ value: t.key, label: t.key === 'addons' && machineApp ? 'App & add-ons' : t.label, to: { name: 'virtual-machines.show', params: { virtualMachine: machine!.id, tab: t.key === tabs[0]!.key ? undefined : t.key } } }))" />

          <MachineMetricsTab v-if="tab === 'metrics'" :org="org" :machine="machine" />

          <div v-else-if="tab === 'disks'" class="flex flex-col gap-4">
          <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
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
          <MachineIsoCard v-if="!['destroyed', 'failed'].includes(machine.status)" :org="org" :machine="machine" :can-manage="canManage" />
          </div>

          <div v-else-if="tab === 'networking'" class="flex flex-col gap-4">
          <MachineNicsPanel :org="org" :machine="machine" :can-manage="canManage" @updated="updated" />
          <section v-if="machine.traffic && !['failed'].includes(machine.status)" class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
            <SectionHeader title="Traffic this month" :hint="machine.traffic.included_out_gb ? `Its plan includes ${machine.traffic.included_out_gb} GB outbound a month. Counted hourly (UTC).` : 'Counted hourly (UTC).'" />
            <dl class="grid gap-4 text-sm sm:grid-cols-3">
              <div><dt class="text-muted-foreground">Outbound</dt><dd class="font-mono text-lg font-semibold">{{ Number(machine.traffic.out_gb).toFixed(2) }} GB</dd></div>
              <div><dt class="text-muted-foreground">Inbound</dt><dd class="font-mono text-lg font-semibold">{{ Number(machine.traffic.in_gb).toFixed(2) }} GB</dd></div>
              <div><dt class="text-muted-foreground">Outbound beyond the included</dt><dd class="font-mono text-lg font-semibold">{{ Number(machine.traffic.billed_out_gb).toFixed(2) }} GB</dd></div>
            </dl>
          </section>
          <FirewallPanel v-if="machine.public_ip_id && !['destroyed', 'failed'].includes(machine.status)" :org="org" :public-ip-id="machine.public_ip_id" :can-manage="canManage" />
          </div>

          <div v-else-if="tab === 'addons'" class="flex flex-col gap-4">
              <section v-if="machineApp" aria-labelledby="app-panel" class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
                <h2 id="app-panel" class="text-[17px] font-bold">App</h2>
                <div class="flex items-center gap-2.5">
                  <AppTile :name="machineApp.name" :logo="machineApp.logo_url" />
                  <div class="min-w-0 flex-1">
                    <RouterLink :to="{ name: 'marketplace.app', params: { app: machineApp.slug } }" class="font-semibold hover:underline">{{ machineApp.name }}</RouterLink>
                    <p class="text-[12.5px]" :class="machineApp.installing ? 'text-warning-foreground' : 'text-muted-foreground'">
                      {{ machineApp.installing ? (machineApp.ready_at ? `Installing · ready about ${timeText(machineApp.ready_at)}` : 'Installs once the machine runs') : 'Installed on first boot' }}</p>
                  </div>
                </div>
                <p v-if="appSteps.length" class="text-[13px] font-semibold">Once it is installed</p>
                <ol v-if="appSteps.length" class="list-decimal pl-5 text-[14px] leading-relaxed text-foreground/80"><li v-for="(s, i) in appSteps" :key="i" class="break-words">{{ s }}</li></ol>
                <p v-if="machineApp.ports.length" class="text-[12.5px] text-muted-foreground">Ports: {{ machineApp.ports.map((p) => `${p.port}/${p.protocol} ${p.purpose}`).join(' · ') }}</p>
              </section>
            <MachineAddonsPanel :org="org" :machine="machine" :can-manage="canManage" />
          </div>
          <MachineBackupsPanel v-else-if="tab === 'backups'" :org="org" :machine="machine" :can-manage="canManage" />
          <MachineSchedulesPanel v-else-if="tab === 'schedules'" :org="org" :machine="machine" :can-manage="canManage" />
          <MachineSettingsPanel v-else-if="tab === 'settings'" :org="org" :machine="machine" :can-manage="canManage" />
          <section v-else-if="tab === 'billing'" class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
            <SectionHeader title="Billing" hint="What this machine and its disks cost: CloudBill's prices for your account, before tax.">
              <span class="rounded-full bg-secondary px-3 py-1.5 text-[13px] font-semibold text-secondary-foreground">{{ billingLabel(machine) }}</span>
            </SectionHeader>
            <div v-if="commitment" class="grid gap-3 rounded-2xl bg-muted p-4 text-sm sm:grid-cols-3">
              <div><p class="text-[12px] text-muted-foreground">This year</p><p class="font-semibold">Month {{ Math.max(1, commitment.installments.invoiced) }} of {{ commitment.installments.count }}</p>
                <p v-if="commitment.term" class="text-[12px] text-muted-foreground">Until {{ dateText(commitment.term.end) }}{{ commitment.auto_renew ? ', then renews' : '' }}</p></div>
              <div><p class="text-[12px] text-muted-foreground">Next instalment</p>
                <p class="font-mono font-semibold">{{ commitment.installments.next?.amount ? formatMoney(commitment.installments.next.amount.amount, commitment.installments.next.amount.currency) : '—' }}</p>
                <p v-if="commitment.installments.next?.due_at" class="text-[12px] text-muted-foreground">{{ dateText(commitment.installments.next.due_at) }}</p></div>
              <div><p class="text-[12px] text-muted-foreground">Leaving now would cost</p>
                <p class="font-mono font-semibold">{{ commitment.early_termination_fee_now ? formatMoney(commitment.early_termination_fee_now.amount, commitment.early_termination_fee_now.currency) : '—' }}</p>
                <p class="text-[12px] text-muted-foreground">plus tax</p></div>
            </div>
            <p v-if="!machine.price && ['destroyed', 'failed'].includes(machine.status)" class="text-sm text-muted-foreground">No longer charged.</p>
            <div class="table-bleed">
              <table class="list-table min-w-[480px]">
                <thead><tr><th>Part</th><th>Price</th><th class="text-right font-semibold">Since last invoice</th></tr></thead>
                <tbody>
                  <tr v-for="r in costRows" :key="r.key">
                    <td><span class="font-medium">{{ r.item }}</span><span v-if="r.note" class="block text-[12px] text-muted-foreground">{{ r.note }}</span></td>
                    <td class="font-mono">{{ r.rate }}</td>
                    <td class="text-right font-mono">{{ r.spent ?? '—' }}</td>
                  </tr>
                  <tr v-if="spend" class="border-t-2 font-semibold"><td>Total</td><td /><td class="text-right font-mono">{{ grandTotal }}</td></tr>
                </tbody>
              </table>
            </div>
            <p v-if="machine.price?.monthly && machine.billing_cycle === 'hourly'" class="text-[13px] text-muted-foreground">The machine alone is about {{ formatMoney(machine.price.monthly.amount, machine.price.monthly.currency) }} for a month of use.</p>
            <p v-if="machine.billing_change_pending" class="text-[13px] text-warning-foreground">A billing change is being finished.</p>
            <p v-if="machine.billing_switch" class="flex flex-wrap items-center gap-2 rounded-xl bg-warning px-3 py-2 text-[13px] text-warning-foreground">
              Switches to {{ cycleLabel(machine.billing_switch.to).toLowerCase() }} when this term ends{{ machine.billing_switch.at ? ` (${dateTimeText(machine.billing_switch.at)})` : '' }}: the next term won't be charged.
              <button v-if="canManage" type="button" class="font-semibold underline" @click="keepRenewing">Keep renewing</button>
            </p>
            <p v-if="machine.scheduled_resize" class="flex flex-wrap items-center gap-2 rounded-xl bg-warning px-3 py-2 text-[13px] text-warning-foreground">
              Resizes to {{ machine.scheduled_resize.size.name }} when the year ends<template v-if="machine.scheduled_resize.at"> ({{ dateTimeText(machine.scheduled_resize.at) }})</template>: stopped, resized and started again.
              <button v-if="canManage" type="button" class="font-semibold underline" @click="cancelResize">Keep this size</button>
            </p>
            <p v-if="machine.running_since" class="text-[13px] text-muted-foreground">Billed since {{ when(machine.running_since) }}<template v-if="machine.destroyed_at"> until {{ when(machine.destroyed_at) }}</template>. Spend is CloudBill's estimate, updated hourly.</p>
            <Button v-if="canChangeBilling" variant="outline" class="h-9 self-start" @click="billingOpen = true">Change billing</Button>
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
              v-for="c in choices"
              :key="c"
              type="button"
              role="radio"
              :aria-checked="choice === c"
              class="flex items-center gap-3 rounded-xl border p-3 text-left"
              :class="choice === c ? 'border-primary bg-accent ring-1 ring-primary' : 'hover:bg-muted'"
              @click="choice = c"
            >
              <span class="font-semibold">{{ choiceLabel(c) }}</span>
              <span v-if="c === currentChoice" class="text-[13px] text-muted-foreground">current</span>
              <span class="ml-auto text-right font-mono">{{ formatMoney(choicePrice(c)!.amount.amount, choicePrice(c)!.amount.currency) }}/{{ unitShort(choicePrice(c)!.unit) }}
                <span v-if="c.endsWith(MONTHLY)" class="block font-sans text-[12px] text-muted-foreground">in monthly instalments</span></span>
            </button>
          </div>
          <p v-if="newPaid && choice !== currentChoice" class="text-[13px] text-muted-foreground">You commit to the term. {{ earlyTerminationText(sizeRules?.[newCycle]) }}</p>
          <p v-if="commitment && choice !== currentChoice" class="text-[13px] text-muted-foreground">
            Paid monthly over its term<template v-if="commitment.term"> until {{ dateText(commitment.term.end) }}</template>: the change happens when that term ends, and the term's instalments stay due.
          </p>
          <div v-else-if="machine.billing_cycle !== 'hourly' && choice !== currentChoice && !newPaid" role="radiogroup" aria-label="When" class="grid gap-2 sm:grid-cols-2">
            <button v-for="w in (['term_end', 'now'] as const)" :key="w" type="button" role="radio" :aria-checked="timing === w" class="rounded-xl border p-3 text-left text-sm"
              :class="timing === w ? 'border-primary bg-accent ring-1 ring-primary' : 'hover:bg-muted'" @click="timing = w">
              <span class="block font-semibold">{{ w === 'term_end' ? 'When this term ends' : 'Now' }}</span>
              <span class="text-[12px] text-muted-foreground">{{ w === 'term_end' ? 'Use the term you paid for; the next one isn\'t charged.' : 'Unused time of this term is credited back.' }}</span>
            </button>
          </div>
          <p v-if="newPaid && choice !== currentChoice && billingEstimate?.instalments" class="text-sm">
            Charged now: <span class="font-mono font-semibold">{{ formatMoney((billingEstimate.instalments.now ?? billingEstimate.instalments.first).amount, billingEstimate.instalments.first.currency) }}</span> plus tax,
            then monthly; {{ formatMoney(billingEstimate.instalments.total.amount, billingEstimate.instalments.total.currency) }} for the year.
          </p>
          <p v-else-if="choice !== currentChoice && !commitment && billingEstimate?.total" class="text-sm">
            {{ newCycle === 'hourly' ? 'About a month' : newCycle === 'monthly' ? 'First month, charged now' : 'First year, charged now' }}:
            <span class="font-mono font-semibold">{{ formatMoney(billingEstimate.total.amount, billingEstimate.total.currency) }}</span> plus tax.
          </p>
          <p v-if="billingEstimate?.wallet_covers === false" class="text-sm font-medium text-destructive">Your wallet doesn't cover this. <RouterLink :to="{ name: 'add-funds' }" class="underline">Add funds</RouterLink> first.</p>
          <p v-if="billingError" class="text-sm font-medium text-destructive">{{ billingError }}</p>
          <DialogFooter>
            <Button type="button" variant="outline" @click="billingOpen = false">Cancel</Button>
            <Button :disabled="changing || choice === currentChoice || billingEstimate?.wallet_covers === false" @click="changeBilling">Change billing</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
      <Dialog v-model:open="resizeOpen">
        <DialogContent class="sm:max-w-lg">
          <DialogHeader>
            <DialogTitle>Resize {{ machine.name }}</DialogTitle>
            <DialogDescription>Change its CPU and memory, bigger or smaller. Its disks stay as they are. Billing moves to the new size's price.</DialogDescription>
          </DialogHeader>
          <Alert v-if="machine.status !== 'stopped' && !resizeLater"><AlertDescription>Stop the machine first: its size changes while it is stopped.</AlertDescription></Alert>
          <div role="radiogroup" aria-label="New size" class="grid gap-2">
            <button v-for="s in resizeChoices" :key="s.id" type="button" role="radio" :aria-checked="resizeTo === s.id" :disabled="s.id === machine.size.id && !s.custom"
              class="flex items-center gap-3 rounded-xl border p-3 text-left text-sm disabled:opacity-50" :class="resizeTo === s.id ? 'border-primary bg-accent ring-1 ring-primary' : 'hover:bg-muted'" @click="resizeTo = s.id">
              <span class="font-semibold">{{ s.name }}</span>
              <span v-if="s.custom" class="font-mono text-muted-foreground">{{ s.custom.min_cpu }}–{{ s.custom.max_cpu }} vCPU · {{ s.custom.min_memory_gb }}–{{ s.custom.max_memory_gb }} GB</span>
              <span v-else class="font-mono text-muted-foreground">{{ s.cpu }} vCPU · {{ memory(s.memory_mb) }}</span>
              <span v-if="s.id === machine.size.id" class="text-[12px] text-muted-foreground">current</span>
              <span class="ml-auto font-mono">{{ s.prices[machine.billing_cycle] ? `${formatMoney(s.prices[machine.billing_cycle]!.amount.amount, s.prices[machine.billing_cycle]!.amount.currency)}${s.custom ? ' per vCPU' : ''}/${unitShort(s.prices[machine.billing_cycle]!.unit)}` : '' }}</span>
            </button>
          </div>
          <CustomSizePicker v-if="resizePlan?.custom" v-model:cpu="resizeCpu" v-model:memory-gb="resizeMemoryGb" :plan="resizePlan.custom" :vcpu-price="resizePlan.prices[machine.billing_cycle] ?? null" :cycle="machine.billing_cycle" />
          <div v-if="resizeTo && machine.paid_monthly && resizePreview?.committed" class="rounded-xl bg-muted p-3 text-[13px]" :class="previewing ? 'opacity-60' : ''">
            <template v-if="resizeLater">
              A smaller size can be chosen when the year ends<template v-if="resizePreview.until"> on {{ dateText(resizePreview.until) }}</template>. Schedule it now: just before then the machine is stopped, resized and started again.
            </template>
            <template v-else-if="resizePreview.after?.instalment && resizePreview.before?.instalment">
              <!-- Now and after, side by side, with the change; amounts are CloudBill's, before tax. -->
              <div class="grid grid-cols-[1fr_auto_auto] items-center gap-x-4 gap-y-2">
                <span class="text-[12px] whitespace-nowrap text-muted-foreground uppercase">Before tax</span>
                <span class="text-right text-[12px] text-muted-foreground uppercase">Now</span>
                <span class="text-right text-[12px] text-muted-foreground uppercase">After</span>
                <template v-for="row in previewRows" :key="row.label">
                  <span class="font-medium">{{ row.label }}</span>
                  <span class="text-right font-mono text-muted-foreground line-through decoration-muted-foreground/40">{{ formatMoney(row.before.amount, row.before.currency) }}</span>
                  <span class="text-right font-mono font-semibold">{{ formatMoney(row.after.amount, row.after.currency) }}
                    <span v-if="row.change" class="ml-1 rounded-full px-1.5 py-0.5 font-sans text-[11px] font-semibold whitespace-nowrap max-sm:mt-0.5 max-sm:ml-auto max-sm:block max-sm:w-fit" :class="row.change.startsWith('+') ? 'bg-warning text-warning-foreground' : 'bg-success text-success-foreground'">{{ row.change }}</span></span>
                </template>
              </div>
              <p class="mt-2 text-[12px] text-muted-foreground">From the next instalment. Tax is added on each invoice.</p>
            </template>
            <template v-else-if="resizePreview.direction === 'down'">A smaller size starts now; {{ resizePreview.rule === 'reduce' ? 'the remaining instalments are lowered' : 'the instalments stay the same until the year ends' }}.</template>
          </div>
          <p v-if="resizeError" class="text-sm text-destructive">{{ resizeError }}</p>
          <DialogFooter>
            <Button variant="outline" @click="resizeOpen = false">Cancel</Button>
            <Button :disabled="resizing || !resizeTo || resizeSame || (machine.status !== 'stopped' && !resizeLater)" @click="resize">{{ resizing ? 'Saving…' : resizeLater ? 'Resize when the year ends' : 'Resize' }}</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </template>
    <MachineRenameDialog v-if="machine" v-model:open="renameOpen" :org="org" :machine="machine" @updated="updated" />
    <MachineSshKeyDialog v-if="machine" v-model:open="keyOpen" :org="org" :machine="machine" @updated="updated" />
    <MachineReinstallDialog v-if="machine" v-model:open="reinstallOpen" :org="org" :machine="machine" @updated="updated" />
    <MachineSecurityGroupsDialog v-if="machine" v-model:open="securityGroupsOpen" :org="org" :machine="machine" @updated="updated" />
    <MachineAffinityDialog v-if="machine" v-model:open="affinityOpen" :org="org" :machine="machine" @updated="updated" />
    <TakeSnapshotDialog v-if="machine" :open="snapshotting !== null" :org="org" :kind="snapshotting ?? 'machine'" :subject="snapshotting === 'machine' ? machine.id : null" :machine-id="machine.id"
      :project-id="machine.project.id" @update:open="(o: boolean) => { if (!o) snapshotting = null }" @taken="startTask('Taking the snapshot')" />
  </div>
</template>
