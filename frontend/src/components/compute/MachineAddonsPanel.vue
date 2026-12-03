<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Plus, X } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { errorMessage, fieldErrors } from '@/lib/api'
import { computeApi, unitShort, type BillingCycle, type Machine, type MachineAddon } from '@/lib/compute'
import { formatMoney } from '@/lib/onboarding'

/** A machine's add-ons (docs/ADDONS.md): what it has, add one (priced at the machine's billing), remove one. */
const props = defineProps<{ org: string; machine: Machine; canManage: boolean }>()
const queries = useQueryClient()
const { data: catalog } = useQuery({ queryKey: computed(() => ['catalog', props.org]), queryFn: () => computeApi.catalog(props.org), staleTime: 5 * 60 * 1000 })
const cycle = computed<BillingCycle>(() => (props.machine.paid_monthly ? 'monthly' : (props.machine.billing_cycle as BillingCycle)))
const has = computed(() => props.machine.addons ?? [])
const offered = computed(() => (catalog.value?.addons ?? []).filter((a) => (!a.os_family || a.os_family === props.machine.image.os_family) && a.prices[cycle.value]))
const addable = computed(() => offered.value.filter((a) => !has.value.some((h) => h.code === a.code)))
const priceOf = (code: string) => {
  const a = offered.value.find((o) => o.code === code)
  const p = a?.prices[cycle.value]
  return a && p ? `${formatMoney(p.amount.amount, p.amount.currency)}/${unitShort[p.unit] ?? p.unit}${({ vcpu: ' per vCPU', gb: ' per GB', machine: '' })[a.per]}` : ''
}
const live = computed(() => ['running', 'stopped'].includes(props.machine.status))

const choosing = ref('')
const busy = ref(false)
const error = ref('')
const removing = ref<MachineAddon | null>(null)
// Kept after the dialog closes: its action runs after it has closed.
const confirmOpen = ref(false)
const refresh = () => queries.invalidateQueries({ queryKey: ['machine', props.org, props.machine.id] })

async function add(): Promise<void> {
  if (!choosing.value) return
  busy.value = true
  error.value = ''
  try {
    const added = await computeApi.addAddon(props.org, props.machine.id, choosing.value)
    toast.success(added.status === 'pending' ? `${added.name} ordered` : `${added.name} added`, { description: added.status === 'pending' ? 'Our team sets it up; billing starts once it is ready.' : undefined })
    choosing.value = ''
    await refresh()
  } catch (e) {
    error.value = fieldErrors(e)?.code ?? errorMessage(e)
  } finally {
    busy.value = false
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
  <section v-if="has.length || (canManage && live && addable.length)" aria-labelledby="addons-panel" class="flex flex-col gap-3">
    <h2 id="addons-panel" class="text-[12px] font-bold tracking-wider text-muted-foreground uppercase">Add-ons</h2>
    <ul v-if="has.length" class="flex flex-col gap-2.5">
      <li v-for="a in has" :key="a.id" class="flex items-start gap-2">
        <div class="min-w-0 flex-1">
          <p class="font-semibold">{{ a.name }}</p>
          <p class="text-[12.5px]" :class="a.status === 'pending' ? 'text-warning-foreground' : 'text-muted-foreground'">
            {{ a.status === 'pending' ? 'Being set up by our team · not billed yet' : priceOf(a.code) || 'Active' }}</p>
          <p v-if="a.note" class="mt-1 text-[13px] break-words whitespace-pre-line text-foreground/80">{{ a.note }}</p>
        </div>
        <Button v-if="canManage" variant="ghost" size="icon" class="size-8 shrink-0" :aria-label="`Remove ${a.name}`" @click="removing = a; confirmOpen = true"><X class="size-4" aria-hidden="true" /></Button>
      </li>
    </ul>
    <div v-if="canManage && live && addable.length" class="flex flex-col gap-2">
      <div class="flex gap-2">
        <Select v-model="choosing">
          <SelectTrigger class="h-9 min-w-0 flex-1" aria-label="Add-on to add"><SelectValue placeholder="Add an add-on" /></SelectTrigger>
          <SelectContent>
            <SelectItem v-for="a in addable" :key="a.code" :value="a.code">{{ a.name }} · {{ priceOf(a.code) }}</SelectItem>
          </SelectContent>
        </Select>
        <Button variant="outline" class="h-9" :disabled="!choosing || busy" @click="add"><Plus class="size-4" aria-hidden="true" />Add</Button>
      </div>
      <p v-if="choosing && offered.find((o) => o.code === choosing)?.delivery === 'staff'" class="text-[12.5px] text-muted-foreground">Our team sets this up; it's billed from when it's ready.</p>
      <p v-if="error" class="text-sm text-destructive" role="alert">{{ error }}</p>
    </div>
    <ConfirmDialog v-model:open="confirmOpen" :title="`Remove ${removing?.name ?? ''}?`" :description="removing?.status === 'pending' ? 'It hasn\'t been set up yet, so nothing is charged.' : 'Its billing stops now. Anything it set up on the machine stays until you remove it.'"
      confirm="Remove" destructive @confirmed="remove" />
  </section>
</template>
