<script setup lang="ts">
import { multiplyAmount } from '@/lib/money'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import AppTile from '@/components/marketplace/AppTile.vue'
import PriceBlock from '@/components/marketplace/PriceBlock.vue'
import PurchaseDialog from '@/components/marketplace/PurchaseDialog.vue'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Textarea } from '@/components/ui/textarea'
import { errorMessage, fieldErrors } from '@/lib/api'
import type { Catalog } from '@/lib/compute'
import { marketplaceApi, type ServiceOrder } from '@/lib/marketplace'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/** One-time services (docs/ADDONS.md §3): order one, our team does it, it is charged once when done. */
const props = defineProps<{ services: Catalog['one_time']; search: string }>()
const auth = useAuth()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
const canManage = computed(() => auth.can('billing.manage'))
const { data: orders } = useQuery({ queryKey: computed(() => ['service-orders', org.value]), queryFn: () => marketplaceApi.orders(org.value), enabled: computed(() => auth.can('billing.view')) })
const waiting = computed(() => (orders.value ?? []).filter((o) => o.status === 'requested' || (o.status === 'done' && o.done_at && Date.now() - Date.parse(o.done_at) < 14 * 864e5)))
const shown = computed(() => {
  const q = props.search.trim().toLowerCase()
  return props.services.filter((s) => !q || `${s.name} ${s.description ?? ''}`.toLowerCase().includes(q))
})

const ordering = ref<Catalog['one_time'][number] | null>(null)
const open = computed({ get: () => ordering.value !== null, set: (v) => { if (!v) ordering.value = null } })
const quantity = ref(1)
const details = ref('')
const error = ref('')
const busy = ref(false)
const totalAmount = computed(() => {
  const p = ordering.value?.price
  return p ? { amount: multiplyAmount(p.amount.amount, Math.max(1, quantity.value || 1)), currency: p.amount.currency } : null
})
const total = computed(() => (totalAmount.value ? formatMoney(totalAmount.value.amount, totalAmount.value.currency) : ''))
const rows = computed(() => {
  const s = ordering.value
  if (!s) return []
  return [
    { label: 'Service', value: s.name },
    { label: 'Price', value: `${formatMoney(s.price.amount.amount, s.price.amount.currency)} each`, strong: true },
    { label: 'How many', value: String(Math.max(1, quantity.value || 1)) },
    { label: 'Total', value: total.value, strong: true },
    { label: 'Tax', value: 'Added on the invoice' },
    { label: 'Charged', value: 'Once the work is done' },
  ]
})
function start(s: Catalog['one_time'][number]): void {
  ordering.value = s
  quantity.value = 1
  details.value = ''
  error.value = ''
}

async function send(): Promise<void> {
  const s = ordering.value
  if (!s) return
  busy.value = true
  error.value = ''
  try {
    await marketplaceApi.order(org.value, { code: s.code, quantity: quantity.value, details: details.value.trim() || null })
    toast.success(`${s.name} ordered`, { description: 'Our team will be in touch; it is charged once the work is done.' })
    ordering.value = null
    await queries.invalidateQueries({ queryKey: ['service-orders', org.value] })
  } catch (e) {
    const f = fieldErrors(e)
    error.value = f?.quantity ?? f?.code ?? errorMessage(e)
  } finally {
    busy.value = false
  }
}

async function cancel(o: ServiceOrder): Promise<void> {
  try {
    await marketplaceApi.cancelOrder(org.value, o.id)
    toast.success(`${o.name} cancelled`)
    await queries.invalidateQueries({ queryKey: ['service-orders', org.value] })
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
</script>

<template>
  <section v-if="shown.length || waiting.length" aria-labelledby="one-time" class="flex flex-col gap-4">
    <div>
      <h2 id="one-time" class="text-lg font-bold">One-time services</h2>
      <p class="text-sm text-muted-foreground">Done once by our team, charged once it's done.</p>
    </div>
    <div v-if="waiting.length" class="flex flex-col gap-3 rounded-[22px] border bg-card p-5">
      <div v-for="o in waiting" :key="o.id" class="flex flex-wrap items-center gap-3 border-t pt-3 first:border-0 first:pt-0">
        <div class="min-w-0 flex-1">
          <p class="font-semibold">{{ o.name }}<span v-if="o.quantity > 1" class="font-normal text-muted-foreground"> × {{ o.quantity }}</span></p>
          <p class="text-[13px]" :class="o.status === 'requested' ? 'text-warning-foreground' : 'text-muted-foreground'">{{ o.status === 'requested' ? 'Waiting for our team · not charged yet' : 'Done · charged' }}</p>
          <p v-if="o.note" class="mt-1 text-[13px] whitespace-pre-line text-foreground/80">{{ o.note }}</p>
        </div>
        <Button v-if="canManage && o.status === 'requested'" variant="outline" size="sm" @click="cancel(o)">Cancel</Button>
      </div>
    </div>
    <div class="grid gap-4 [grid-template-columns:repeat(auto-fill,minmax(260px,1fr))]">
      <article v-for="s in shown" :key="s.code" class="flex flex-col gap-3 rounded-[20px] border bg-card p-5">
        <div class="flex items-center gap-3">
          <AppTile :name="s.name" :logo="null" />
          <span class="min-w-0"><span class="block text-base font-semibold">{{ s.name }}</span><span class="block text-[12.5px] text-muted-foreground">One-time</span></span>
        </div>
        <p class="text-sm leading-relaxed text-foreground/80">{{ s.description }}</p>
        <p v-if="s.details" class="flex-1 text-[13px] leading-relaxed whitespace-pre-line text-muted-foreground">{{ s.details }}</p>
        <div v-else class="flex-1" />
        <PriceBlock :amount="formatMoney(s.price.amount.amount, s.price.amount.currency)" unit="each" :lines="['Plus tax · charged once it\'s done']" />
        <Button variant="outline" class="h-10 rounded-[10px] border-primary text-sm font-semibold text-primary hover:bg-secondary" :disabled="!canManage" :title="canManage ? undefined : 'Only those who manage billing can order.'" @click="start(s)">Order</Button>
      </article>
    </div>

    <PurchaseDialog v-model:open="open" :title="`Order ${ordering?.name ?? ''}`" description="Our team gets in touch and does the work."
      :rows="rows" :notes="['Nothing is charged until the work is done, and you can cancel until then.', 'Tax is added on the invoice.']"
      :due="totalAmount" :confirm="`Order · ${total}`" :busy="busy" :error="error" @confirm="send">
          <FormField id="order-quantity" label="How many" hint="Hours, machines or sites, as the service describes.">
            <Input id="order-quantity" v-model.number="quantity" type="number" min="1" max="1000" class="h-10 w-32" />
          </FormField>
          <FormField id="order-details" label="What you need (optional)">
            <Textarea id="order-details" v-model="details" rows="4" maxlength="2000" placeholder="What to move, from where, and a good time to reach you." />
          </FormField>
    </PurchaseDialog>
  </section>
</template>
