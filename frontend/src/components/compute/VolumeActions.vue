<script setup lang="ts">
import { multiplyAmount } from '@/lib/money'
import { refDebounced } from '@vueuse/core'
import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/vue-query'
import { CalendarClock, Camera, Disc3, Expand, Link2, MoreHorizontal, Receipt, Trash2, Undo2, Unlink } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { toast } from 'vue-sonner'

import ChangeBillingDialog from '@/components/billing/ChangeBillingDialog.vue'
import ChooseMachineDialog from '@/components/compute/ChooseMachineDialog.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import CreateTemplateDialog from '@/components/images/CreateTemplateDialog.vue'
import SnapshotSchedulesDialog from '@/components/storage/SnapshotSchedulesDialog.vue'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { Input } from '@/components/ui/input'
import { errorMessage, fieldErrors } from '@/lib/api'
import { billingApi } from '@/lib/billing'
import { computeApi, cycleLabel, paidMonthlyLabel, storageApi, unitShort, type BillingCycle, type Volume } from '@/lib/compute'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'
import { startTask } from '@/lib/tasks'

/** A volume's actions in a "⋯" menu: grow, attach (choose a machine), detach and delete (both confirmed). A boot disk can only grow. */
const props = defineProps<{ org: string; volume: Volume }>()
const queries = useQueryClient()

const busy = ref(false)
const boot = computed(() => props.volume.kind === 'boot')
const can = computed(() => ({ grow: ['available', 'attached'].includes(props.volume.status), attach: !boot.value && props.volume.status === 'available',
  detach: !boot.value && props.volume.status === 'attached', delete: !boot.value && props.volume.status === 'available',
  billing: !boot.value && ['available', 'attached'].includes(props.volume.status) }))
const schedulesOpen = ref(false)
const templateOpen = ref(false)   // a boot disk: a template of it (its machine stopped)
const refresh = () => queries.invalidateQueries({ queryKey: ['volumes', props.org] })

// Change billing (a boot disk follows its machine): the disk's prices, CloudBill's rules for paying monthly, and its year if it is paid monthly.
const auth = useAuth()
const billingOpen = ref(false)
const billingError = ref('')
const { data: terms } = useQuery({ queryKey: computed(() => ['billing-terms', props.org]), queryFn: () => billingApi.terms(props.org),
  enabled: computed(() => billingOpen.value && props.volume.paid_monthly && auth.can('billing.view')) })
const commitment = computed(() => terms.value?.find((t) => t.key === `volume:${props.volume.id}`)?.commitment ?? null)
async function changeBilling(cycle: BillingCycle, paid: boolean, timing: 'now' | 'term_end'): Promise<void> {
  busy.value = true
  billingError.value = ''
  try {
    await storageApi.changeBilling(props.org, props.volume.id, cycle, timing, paid)
    await refresh()
    queries.invalidateQueries({ queryKey: ['billing-terms', props.org] })
    billingOpen.value = false
    toast.success(timing === 'term_end' ? `${props.volume.name}: ${(paid ? paidMonthlyLabel(cycle) : cycleLabel(cycle)).toLowerCase()} from the end of its term` : `${props.volume.name} is billed ${(paid ? paidMonthlyLabel(cycle) : cycleLabel(cycle)).toLowerCase()}`)
  } catch (e) {
    billingError.value = fieldErrors(e)?.billing_cycle ?? fieldErrors(e)?.paid_monthly ?? errorMessage(e)
  } finally {
    busy.value = false
  }
}
async function keepBilling(): Promise<void> {
  try {
    await storageApi.cancelBillingSwitch(props.org, props.volume.id)
    await refresh()
    toast.success(`${props.volume.name} keeps its billing`)
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

const attachOpen = ref(false)
const attachError = ref('')
async function attach(machine: string): Promise<void> {
  busy.value = true
  attachError.value = ''
  try {
    await storageApi.attach(props.org, props.volume.id, machine)
    attachOpen.value = false
    await refresh()
    startTask(`Attaching volume ${props.volume.name}`)
  } catch (e) {
    attachError.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

// Grow: a larger size, never smaller (CloudStack resizeVolume). The file system is extended inside the machine.
// The catalog (plans and prices of disks): read before the dialogs that use it, and cached.
const { data: catalog } = useQuery({ queryKey: computed(() => ['catalog', props.org]), queryFn: () => computeApi.catalog(props.org), staleTime: 5 * 60 * 1000 })
const growOpen = ref(false)
const growTo = ref(0)
const growPlan = ref('')   // a plan of its class (CloudStack changeOfferingForVolume), or '' for the custom size below
const growError = ref('')
// Plans of its storage class in its region (a boot disk has none: it grows by size); smaller ones are shown, not offered.
const plansHere = computed(() => boot.value ? [] : (catalog.value?.storage_classes.find((c) => c.id === props.volume.storage_class?.id)?.plans ?? [])
  .filter((p) => p.region_ids.includes(props.volume.region.id)))
const growSize = computed(() => plansHere.value.find((p) => p.id === growPlan.value)?.size_gb ?? growTo.value)
// Priced once the typed size settles (not on every keystroke).
const pricedGrowSize = refDebounced(growSize, 400)
function openGrow(): void { growTo.value = props.volume.size_gb + 10; growPlan.value = ''; growError.value = ''; growOpen.value = true }
// What it costs now and after (CloudBill's price for the size, on its billing): shown before resizing, as for a machine.
const place = computed(() => props.volume.storage_class ? { region_id: props.volume.region.id, storage_class_id: props.volume.storage_class.id } : undefined)
const { data: priceNow } = useQuery({ queryKey: computed(() => ['volume-estimate', props.org, props.volume.size_gb, props.volume.billing_cycle, props.volume.paid_monthly, '', props.volume.region.id, props.volume.storage_class?.id]),
  queryFn: () => storageApi.estimate(props.org, props.volume.size_gb, props.volume.billing_cycle, props.volume.paid_monthly, undefined, place.value), enabled: growOpen })
const { data: priceAfter, isFetching: pricing } = useQuery({ queryKey: computed(() => ['volume-estimate', props.org, pricedGrowSize.value, props.volume.billing_cycle, props.volume.paid_monthly, '', props.volume.region.id, props.volume.storage_class?.id]),
  queryFn: () => storageApi.estimate(props.org, pricedGrowSize.value, props.volume.billing_cycle, props.volume.paid_monthly, undefined, place.value),
  enabled: computed(() => growOpen.value && pricedGrowSize.value > props.volume.size_gb && pricedGrowSize.value <= 2000), placeholderData: keepPreviousData })
const period = computed(() => ({ hourly: 'About a month', monthly: 'Per month', annual: 'Per year' } as Record<string, string>)[props.volume.billing_cycle] ?? 'Per period')
const money = (m: { amount: string; currency: string } | null | undefined) => (m ? formatMoney(m.amount, m.currency) : '—')
// A ready-made size: CloudBill's quote for it; a typed size: the per-GB price × GB, exactly.
const planPrice = (id: string) => { const p = priceNow.value?.plan_prices?.[id]; return p ? `${formatMoney(p.amount.amount, p.amount.currency)}/${unitShort(p.unit)}` : '' }
const sizePrice = (gb: number) => { const u = priceNow.value?.unit_price; return u ? `${formatMoney(multiplyAmount(u.amount.amount, gb), u.amount.currency)}/${unitShort(u.unit)}` : '' }
async function grow(): Promise<void> {
  busy.value = true
  growError.value = ''
  try {
    await storageApi.grow(props.org, props.volume.id, growPlan.value ? { volume_plan_id: growPlan.value } : { size_gb: growTo.value })
    growOpen.value = false
    await refresh()
    await queries.invalidateQueries({ queryKey: ['machine', props.org] })
    startTask(`Resizing volume ${props.volume.name} to ${growSize.value} GB`)
  } catch (e) {
    growError.value = fieldErrors(e)?.size_gb ?? fieldErrors(e)?.volume_plan_id ?? errorMessage(e)
  } finally {
    busy.value = false
  }
}

const confirming = ref<'detach' | 'delete'>('detach')
const confirmOpen = ref(false)
const ask = (action: 'detach' | 'delete') => { confirming.value = action; confirmOpen.value = true }
const confirmText = computed(() => confirming.value === 'detach'
  ? { title: `Detach ${props.volume.name}?`, description: `${props.volume.virtual_machine?.name ?? 'The machine'} loses access to the disk: unmount it first so nothing is being written. The data stays on the volume, which is still billed.`, label: 'Detach volume', destructive: false }
  : { title: `Delete ${props.volume.name}?`, description: `The volume and all its data are deleted for good. Its charges stop once it is gone.${props.volume.paid_monthly ? ' It is paid monthly for a year: deleting it now ends that year early, and leaving early may cost the remaining instalments.' : ''}`, label: 'Delete volume', destructive: true })
async function confirmed(): Promise<void> {
  busy.value = true
  try {
    if (confirming.value === 'detach') await storageApi.detach(props.org, props.volume.id)
    else await storageApi.destroy(props.org, props.volume.id)
    await refresh()
    startTask(`${confirming.value === 'detach' ? 'Detaching' : 'Deleting'} volume ${props.volume.name}`)
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div v-if="can.grow || can.attach || can.detach || can.delete || can.billing">
    <DropdownMenu>
      <DropdownMenuTrigger as-child>
        <Button variant="ghost" size="icon" class="relative z-10 size-8" :aria-label="`Actions for ${volume.name}`" :disabled="busy || volume.busy"><MoreHorizontal class="size-4" aria-hidden="true" /></Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" class="w-44">
        <DropdownMenuItem v-if="can.grow" @select="openGrow"><Expand class="size-4" aria-hidden="true" />Resize…</DropdownMenuItem>
        <DropdownMenuItem v-if="can.attach" @select="attachError = ''; attachOpen = true"><Link2 class="size-4" aria-hidden="true" />Attach…</DropdownMenuItem>
        <DropdownMenuItem v-if="can.detach" @select="ask('detach')"><Unlink class="size-4" aria-hidden="true" />Detach…</DropdownMenuItem>
        <DropdownMenuItem v-if="boot && volume.status === 'attached'" @select="templateOpen = true"><Disc3 class="size-4" aria-hidden="true" />Create template…</DropdownMenuItem>
        <DropdownMenuItem v-if="can.grow && !boot" @select="schedulesOpen = true"><CalendarClock class="size-4" aria-hidden="true" />Recurring snapshots…</DropdownMenuItem>
        <DropdownMenuItem v-if="can.billing" @select="billingError = ''; billingOpen = true"><Receipt class="size-4" aria-hidden="true" />Change billing…</DropdownMenuItem>
        <DropdownMenuItem v-if="can.grow" as-child><RouterLink :to="{ name: 'snapshots.index', params: { tab: 'volumes' }, query: { of: volume.id, name: volume.name } }"><Camera class="size-4" aria-hidden="true" />Snapshots</RouterLink></DropdownMenuItem>
        <DropdownMenuItem v-if="can.billing && volume.billing_switch" @select="keepBilling"><Undo2 class="size-4" aria-hidden="true" />Keep current billing</DropdownMenuItem>
        <template v-if="can.delete">
          <DropdownMenuSeparator />
          <DropdownMenuItem class="text-destructive focus:text-destructive" @select="ask('delete')"><Trash2 class="size-4" aria-hidden="true" />Delete…</DropdownMenuItem>
        </template>
      </DropdownMenuContent>
    </DropdownMenu>
    <ChooseMachineDialog
      v-model:open="attachOpen"
      :org="org"
      :region-id="volume.region.id"
      :project-id="volume.project.id"
      :title="`Attach ${volume.name}`"
      description="It appears as a new disk on the machine. Format and mount it the first time you use it."
      confirm="Attach"
      :busy="busy"
      :error="attachError"
      @chosen="attach"
    />
    <Dialog v-model:open="growOpen">
      <DialogContent class="sm:max-w-lg">
        <DialogHeader>
          <DialogTitle>Resize {{ volume.name }}</DialogTitle>
          <DialogDescription>{{ volume.plan ? `Now on ${volume.plan.name} (${volume.size_gb} GB). ` : `Now ${volume.size_gb} GB. ` }}A disk can grow but never shrink. Billing moves to the new size when it's done. Afterwards, extend the file system inside the machine{{ boot ? ' (most Linux images do this at the next boot)' : '' }}.</DialogDescription>
        </DialogHeader>
        <div v-if="plansHere.length" role="radiogroup" aria-label="Plan" class="grid gap-2">
          <button v-for="p in plansHere" :key="p.id" type="button" role="radio" :aria-checked="growPlan === p.id" :disabled="p.size_gb <= volume.size_gb"
            class="flex items-center gap-3 rounded-xl border p-3 text-left text-sm disabled:opacity-50" :class="growPlan === p.id ? 'border-primary bg-accent ring-1 ring-primary' : 'hover:bg-muted'" @click="growPlan = p.id">
            <span class="font-semibold">{{ p.name }}</span><span class="font-mono text-muted-foreground">{{ p.size_gb }} GB</span>
            <span v-if="volume.plan?.id === p.id" class="text-[12px] text-muted-foreground">current</span>
            <span class="ml-auto font-mono">{{ planPrice(p.id) }}</span>
          </button>
        </div>
        <div class="flex items-center gap-3 rounded-xl border p-3" :class="growPlan === '' ? 'border-primary ring-1 ring-primary' : ''">
          <label for="grow-size" class="text-sm font-semibold">Custom size</label>
          <Input id="grow-size" v-model.number="growTo" type="number" :min="volume.size_gb + 1" max="2000" step="10" class="h-10 w-28 font-mono" :aria-invalid="!!growError" @focus="growPlan = ''" @input="growPlan = ''" />
          <span class="text-sm text-muted-foreground">GB</span>
          <span class="ml-auto font-mono text-sm">{{ sizePrice(growTo) }}</span>
        </div>
        <!-- Now and after, side by side, with the change; amounts are CloudBill's, before tax. -->
        <div v-if="growSize > volume.size_gb && priceNow?.total && priceAfter?.total" class="rounded-xl bg-muted p-3 text-[13px]" :class="pricing || pricedGrowSize !== growSize ? 'opacity-60' : ''">
          <div class="grid grid-cols-[1fr_auto_auto] items-center gap-x-4 gap-y-2">
            <span class="text-[12px] whitespace-nowrap text-muted-foreground uppercase">Before tax</span>
            <span class="text-right text-[12px] text-muted-foreground uppercase">Now · {{ volume.size_gb }} GB</span>
            <span class="text-right text-[12px] text-muted-foreground uppercase">After · {{ growSize }} GB</span>
            <span class="font-medium">{{ period }}</span>
            <span class="text-right font-mono text-muted-foreground line-through decoration-muted-foreground/40">{{ money(priceNow.total) }}</span>
            <span class="text-right font-mono font-semibold">{{ money(priceAfter.total) }}</span>
          </div>
          <p class="mt-2 text-[12px] text-muted-foreground">Billed at the new size from when the resize is done. Tax is added on the invoice.</p>
        </div>
        <p v-if="growError" class="text-sm text-destructive">{{ growError }}</p>
        <DialogFooter>
          <Button variant="outline" @click="growOpen = false">Cancel</Button>
          <Button :disabled="busy || growSize <= volume.size_gb" @click="grow">{{ busy ? 'Resizing…' : `Resize to ${growSize} GB` }}</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
    <CreateTemplateDialog v-model:open="templateOpen" :org="org" from="volume" :source="{ id: volume.id, name: volume.virtual_machine?.name ?? volume.name, region_id: volume.region.id, size_gb: volume.size_gb }" />
    <SnapshotSchedulesDialog v-model:open="schedulesOpen" :org="org" :volume="volume" :can-manage="auth.can('resources.manage')" />
    <ChangeBillingDialog
      v-model:open="billingOpen"
      :name="volume.name"
      :cycle="volume.billing_cycle"
      :paid-monthly="volume.paid_monthly"
      :prices="catalog?.disk?.prices"
      :rules="catalog?.disk?.paid_monthly"
      :commitment="commitment"
      unit-note="per GB"
      :busy="busy"
      :error="billingError"
      @change="changeBilling"
    />
    <ConfirmDialog v-model:open="confirmOpen" :title="confirmText.title" :description="confirmText.description" :confirm="confirmText.label" :destructive="confirmText.destructive" @confirmed="confirmed" />
  </div>
</template>
