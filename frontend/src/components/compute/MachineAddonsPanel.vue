<script setup lang="ts">
import { multiplyAmount } from '@/lib/money'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Trash2 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import AppTile from '@/components/marketplace/AppTile.vue'
import PriceBlock from '@/components/marketplace/PriceBlock.vue'
import PurchaseDialog from '@/components/marketplace/PurchaseDialog.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { errorMessage, fieldErrors } from '@/lib/api'
import { cycleLabel, computeApi, type BillingCycle, type CatalogAddon, type Machine, type MachineAddon } from '@/lib/compute'
import { formatMoney } from '@/lib/onboarding'

/** The machine's add-ons tab (docs/ADDONS.md): what it has, and what can be added, priced at the machine's billing. */
const props = defineProps<{ org: string; machine: Machine; canManage: boolean }>()
const queries = useQueryClient()
const { data: catalog } = useQuery({ queryKey: computed(() => ['catalog', props.org]), queryFn: () => computeApi.catalog(props.org), staleTime: 5 * 60 * 1000 })
const cycle = computed<BillingCycle>(() => (props.machine.paid_monthly ? 'monthly' : (props.machine.billing_cycle as BillingCycle)))
const has = computed(() => props.machine.addons ?? [])
const offered = computed(() => (catalog.value?.addons ?? []).filter((a) => (!a.os_family || a.os_family === props.machine.image.os_family) && a.prices[cycle.value]))
const addable = computed(() => offered.value.filter((a) => !has.value.some((h) => h.code === a.code)))
const unitWord: Record<string, string> = { hour: 'hour', month: 'month', year: 'year' }
const per = { machine: 'Per machine', vcpu: 'Per vCPU', gb: 'Per GB of boot disk' }
const perLower = { machine: 'per machine', vcpu: 'per vCPU', gb: 'per GB of boot disk' }
function price(a: CatalogAddon): { amount: string; unit: string; lines: string[] } | null {
  const p = a.prices[cycle.value]
  return p ? { amount: formatMoney(p.amount.amount, p.amount.currency), unit: `/ ${unitWord[p.unit] ?? p.unit}`,
    lines: [`${per[a.per]} · plus tax`, a.delivery === 'staff' ? 'Set up by our team first' : 'Ready as soon as it\'s added'] } : null
}
const priceText = (code: string) => {
  const a = offered.value.find((o) => o.code === code)
  const p = a ? price(a) : null
  return p ? `${p.amount} ${p.unit} · ${perLower[a!.per]}` : ''
}
const live = computed(() => ['running', 'stopped'].includes(props.machine.status))

const busy = ref<string | null>(null)
const error = ref('')
// Kept after the dialog closes: its action runs after it has closed.
const removing = ref<MachineAddon | null>(null)
const confirmOpen = ref(false)
const refresh = () => queries.invalidateQueries({ queryKey: ['machine', props.org, props.machine.id] })

// Adding asks first: the price for this machine (its vCPUs or disk size), when it is charged, how it ends.
const buying = ref<CatalogAddon | null>(null)
const buyOpen = ref(false)
const units = (a: CatalogAddon) => (a.per === 'vcpu' ? props.machine.size.cpu : a.per === 'gb' ? props.machine.boot_disk_gb : 1)
const estimate = computed(() => {
  const a = buying.value
  const p = a?.prices[cycle.value]
  return a && p ? { amount: multiplyAmount(p.amount.amount, units(a)), currency: p.amount.currency } : null
})
const buyRows = computed(() => {
  const a = buying.value
  const p = a?.prices[cycle.value]
  if (!a || !p || !estimate.value) return []
  const unit = unitWord[p.unit] ?? p.unit
  return [
    { label: 'Add-on', value: a.name },
    { label: 'Machine', value: props.machine.name },
    { label: 'Price', value: `${formatMoney(p.amount.amount, p.amount.currency)} / ${unit} ${perLower[a.per]}`, strong: true },
    ...(a.per !== 'machine' ? [{ label: 'For this machine', value: a.per === 'vcpu' ? `${units(a)} vCPU` : `${units(a)} GB` }] : []),
    { label: 'Total', value: `${formatMoney(estimate.value.amount, estimate.value.currency)} / ${unit}`, strong: true },
    { label: 'Tax', value: 'Added on the invoice' },
    { label: 'Charged', value: a.delivery === 'staff' ? 'Once our team has set it up' : 'From now, with the machine' },
  ]
})
const buyNotes = computed(() => [
  'Billed with the machine until you remove it or delete the machine; removing it credits the unused part.',
  ...(cycle.value === 'hourly' ? ['On an hourly machine, add-ons are billed by the month.'] : []),
])
function ask(a: CatalogAddon): void {
  error.value = ''
  buying.value = a
  buyOpen.value = true
}

async function add(code: string): Promise<void> {
  busy.value = code
  error.value = ''
  try {
    const added = await computeApi.addAddon(props.org, props.machine.id, code)
    buyOpen.value = false
    toast.success(added.status === 'pending' ? `${added.name} ordered` : `${added.name} added`, { description: added.status === 'pending' ? 'Our team sets it up; billing starts once it is ready.' : undefined })
    await refresh()
  } catch (e) {
    error.value = fieldErrors(e)?.code ?? errorMessage(e)
  } finally {
    busy.value = null
  }
}

async function remove(): Promise<void> {
  const addon = removing.value
  if (!addon) return
  try {
    await computeApi.removeAddon(props.org, props.machine.id, addon.id)
    toast.success(`${addon.name} removed`)
    await refresh()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
</script>

<template>
  <section aria-labelledby="addons-panel" class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
    <div>
      <h2 id="addons-panel" class="text-[17px] font-bold">Add-ons</h2>
      <p class="text-sm text-muted-foreground">Extra services for this machine, billed with it ({{ cycle === 'hourly' ? 'hourly machines pay add-ons monthly' : `billed ${cycleLabel(cycle).toLowerCase()}` }}).</p>
    </div>

    <ul v-if="has.length" class="flex flex-col divide-y rounded-2xl border">
      <li v-for="a in has" :key="a.id" class="flex items-center gap-3 px-4 py-3">
        <AppTile :name="a.name" :logo="null" size="sm" />
        <div class="min-w-0 flex-1">
          <p class="font-semibold">{{ a.name }}</p>
          <p class="text-[13px]" :class="a.status === 'pending' ? 'text-warning-foreground' : 'text-muted-foreground'">
            {{ a.status === 'pending' ? 'Being set up by our team · not billed yet' : `Active · ${priceText(a.code)}` }}</p>
          <p v-if="a.note" class="mt-1 text-[13px] break-words whitespace-pre-line text-foreground/80">{{ a.note }}</p>
        </div>
        <Button v-if="canManage" variant="danger-ghost" size="icon-sm" class="shrink-0" :aria-label="`Remove ${a.name}`" :title="`Remove ${a.name}`" @click="removing = a; confirmOpen = true"><Trash2 class="size-4" aria-hidden="true" /></Button>
      </li>
    </ul>
    <p v-else class="text-sm text-muted-foreground">No add-ons on this machine yet.</p>

    <template v-if="canManage && live && addable.length">
      <h3 class="mt-2 text-[15px] font-bold">Available</h3>
      <div class="grid gap-3 [grid-template-columns:repeat(auto-fill,minmax(240px,1fr))]">
        <article v-for="a in addable" :key="a.code" class="flex flex-col gap-3 rounded-2xl border p-4">
          <div class="flex items-center gap-3">
            <AppTile :name="a.name" :logo="null" size="sm" />
            <p class="min-w-0 font-semibold">{{ a.name }}</p>
          </div>
          <p class="flex-1 text-[13px] leading-relaxed text-foreground/80">{{ a.description }}</p>
          <PriceBlock v-if="price(a)" v-bind="price(a)!" />
          <Button variant="outline" class="h-10 rounded-[10px] border-primary text-sm font-semibold text-primary hover:bg-secondary" :disabled="busy !== null" @click="ask(a)">
            Add to this machine</Button>
        </article>
      </div>
    </template>
    <PurchaseDialog v-model:open="buyOpen" :title="`Add ${buying?.name ?? ''} to ${machine.name}`" :description="buying?.description ?? undefined" :rows="buyRows" :notes="buyNotes"
      :due="estimate" confirm="Add to this machine" :busy="busy !== null" :error="error" @confirm="buying && add(buying.code)" />
    <ConfirmDialog v-model:open="confirmOpen" :title="`Remove ${removing?.name ?? ''}?`" :description="removing?.status === 'pending' ? 'It hasn\'t been set up yet, so nothing is charged.' : 'Its billing stops now. Anything it set up on the machine stays until you remove it.'"
      confirm="Remove" destructive @confirmed="remove" />
  </section>
</template>
