<script setup lang="ts">
import { dateTimeText } from '@/lib/dates'
import PageHeader from '@/components/layout/PageHeader.vue'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { CreditCard, Smartphone } from 'lucide-vue-next'
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { toast } from 'vue-sonner'

import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { billingApi, useBalance, type PaymentMethod } from '@/lib/billing'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/**
 * Saved cards and UPI AutoPay (design: Workspace — Billing, Payment methods). Saved on CloudBill's hosted page at the
 * gateway; we only ever see brand, last four and expiry. Back from that page, the list is re-read for a short while,
 * since the gateway confirms the method a moment later.
 */
const auth = useAuth()
const route = useRoute()
const router = useRouter()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
const waiting = ref(route.query.returned === 'payment-method')
const { data: methods, error } = useQuery({
  queryKey: computed(() => ['payment-methods', org.value]),
  queryFn: () => billingApi.paymentMethods(org.value),
  enabled: computed(() => auth.can('billing.view')),
  refetchInterval: () => (waiting.value ? 3000 : false),
})
onMounted(() => {
  if (!waiting.value) return
  void router.replace({ query: {} })
  setTimeout(() => { waiting.value = false }, 30_000)
})

const busy = ref('')
async function add(type: 'card' | 'upi_autopay'): Promise<void> {
  busy.value = type
  try {
    window.location.assign((await billingApi.addPaymentMethod(org.value, type)).url)
  } catch (e) {
    toast.error(errorMessage(e))
    busy.value = ''
  }
}
async function makeDefault(m: PaymentMethod): Promise<void> {
  busy.value = m.id
  try {
    await billingApi.makeDefault(org.value, m.id)
    await queries.invalidateQueries({ queryKey: ['payment-methods', org.value] })
    toast.success(`${label(m)} is now your default`)
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    busy.value = ''
  }
}
// The confirm dialog's open state is its own ref, so closing it never clears the method before the handler runs.
const removing = ref<PaymentMethod | null>(null)
const confirmOpen = ref(false)
async function remove(): Promise<void> {
  const m = removing.value
  if (!m) return
  busy.value = m.id
  try {
    await billingApi.removePaymentMethod(org.value, m.id)
    await queries.invalidateQueries({ queryKey: ['payment-methods', org.value] })
    toast.success(`Removed ${label(m)}`)
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    busy.value = ''
  }
}
const label = (m: PaymentMethod) => (m.type === 'card' ? `${m.brand ?? 'Card'} •••• ${m.last4 ?? ''}` : m.type === 'upi_autopay' ? 'UPI AutoPay' : 'Bank mandate')
const expiry = (m: PaymentMethod) => (m.expiry_month && m.expiry_year ? `expires ${String(m.expiry_month).padStart(2, '0')}/${String(m.expiry_year).slice(-2)}` : null)
const { data: balance } = useBalance(org, computed(() => auth.can('billing.view')))
const postpaid = computed(() => balance.value?.payment_model === 'postpaid')
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Payment methods">
      <template #description><span>Saved securely with our payment partner. We never see your full card number.</span></template>
      <template #actions>
        <template v-if="auth.can('billing.manage')">
        <Button variant="outline" :disabled="!!busy" @click="add('upi_autopay')"><Smartphone class="size-4" aria-hidden="true" /><span class="hidden sm:inline">Add UPI AutoPay</span><span class="sm:hidden">UPI</span></Button>
        <Button :disabled="!!busy" @click="add('card')"><CreditCard class="size-4" aria-hidden="true" /><span class="hidden sm:inline"><span class="hidden sm:inline">{{ busy === 'card' ? 'Opening…' : 'Add a card' }}</span><span class="sm:hidden">Card</span></span><span class="sm:hidden">Card</span></Button>
        </template>
      </template>
    </PageHeader>

    <Alert v-if="!auth.can('billing.view')"><AlertDescription>Your role doesn't include billing. Ask an owner or admin.</AlertDescription></Alert>
    <Alert v-else-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!methods" class="h-40 rounded-[22px]" />
    <template v-else>
      <Alert v-if="waiting"><AlertDescription>Confirming your new payment method with the bank… it appears here in a moment.</AlertDescription></Alert>
      <section v-if="!methods.length" class="flex flex-col items-center gap-2 rounded-[22px] border bg-card p-10 text-center">
        <span class="flex size-12 items-center justify-center rounded-2xl bg-secondary text-primary"><CreditCard class="size-6" aria-hidden="true" /></span>
        <h2 class="text-lg font-bold">No saved payment methods</h2>
        <p class="max-w-md text-sm text-muted-foreground">Save a card or UPI AutoPay to pay invoices without typing your details each time.</p>
      </section>
      <div v-else class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
        <article v-for="m in methods" :key="m.id" class="flex min-w-0 flex-col gap-4 rounded-[22px] border bg-card p-5" :class="m.is_default ? 'border-primary ring-1 ring-primary' : ''">
          <div class="flex items-start gap-3">
            <span class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-secondary text-primary"><component :is="m.type === 'card' ? CreditCard : Smartphone" class="size-5" aria-hidden="true" /></span>
            <div class="min-w-0 flex-1">
              <p class="font-mono text-[15px] font-semibold">{{ label(m) }}</p>
              <p class="text-[13px] text-muted-foreground">{{ expiry(m) ?? (m.mandate ? `up to ${formatMoney(m.mandate.max_amount.amount, m.mandate.max_amount.currency)} a payment` : `added ${dateTimeText(m.added_at)}`) }}</p>
            </div>
            <span v-if="m.is_default" class="rounded-full bg-secondary px-2.5 py-1 text-[12px] font-semibold text-secondary-foreground">Default</span>
          </div>
          <div v-if="auth.can('billing.manage')" class="mt-auto flex gap-2">
            <Button v-if="!m.is_default" variant="outline" size="sm" :disabled="busy === m.id" @click="makeDefault(m)">Make default</Button>
            <Button variant="ghost" size="sm" class="text-destructive hover:bg-destructive/10 hover:text-destructive" :disabled="busy === m.id" @click="removing = m; confirmOpen = true">Remove</Button>
          </div>
        </article>
      </div>
      <p class="text-[13px] text-muted-foreground">{{ postpaid ? 'Your invoices are charged to the default method when they are issued.' : 'Use them to pay invoices and add funds.' }}</p>
    </template>

    <ConfirmDialog
      v-model:open="confirmOpen"
      :title="`Remove ${removing ? label(removing) : 'this method'}?`"
      :description="postpaid ? 'Pay later needs a saved method: if this is your only one, invoices can no longer be charged automatically.' : 'It will no longer be charged. You can add it again any time.'"
      confirm="Remove"
      destructive
      @confirmed="remove"
    />
  </div>
</template>
