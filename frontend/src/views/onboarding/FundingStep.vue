<script setup lang="ts">
import { computed, ref } from 'vue'

import TopUpForm from '@/components/billing/TopUpForm.vue'
import ChoiceCards from '@/components/forms/ChoiceCards.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { errorMessage, fieldErrors } from '@/lib/api'
import { formatMoney, onboardingApi, scrollToTop, type OnboardingState } from '@/lib/onboarding'

/**
 * Paying in (step 5): a wallet top-up for prepaid, or saving a card / UPI AutoPay for pay later. Both happen on
 * CloudBill's secure pages; amounts, GST and totals are CloudBill's figures, never computed here.
 */
const props = defineProps<{ org: string; state: OnboardingState; canPay: boolean }>()
const emit = defineEmits<{ done: [OnboardingState]; switchToPrepaid: [] }>()

const currency = computed(() => props.state.currency ?? 'INR')
const method = ref<'card' | 'upi_autopay' | null>('card')
const failure = ref('')
const busy = ref(false)

async function attempt(action: () => Promise<void>): Promise<void> {
  busy.value = true
  failure.value = ''
  try {
    await action()
  } catch (error) {
    failure.value = (fieldErrors(error) && Object.values(fieldErrors(error)!)[0]) || errorMessage(error)
    scrollToTop()
  } finally {
    busy.value = false
  }
}
const saveMethod = () => attempt(async () => { window.location.assign((await onboardingApi.paymentMethodLink(props.org, method.value ?? 'card')).url) })
const simulate = () => attempt(async () => { emit('done', await onboardingApi.simulateSavedCard(props.org)) })
const methods = [
  { value: 'card' as const, title: 'Credit or debit card', hint: 'Visa, Mastercard, RuPay' },
  { value: 'upi_autopay' as const, title: 'UPI AutoPay', hint: 'Approve once in your UPI app' },
]
</script>

<template>
  <div class="flex flex-col gap-6">
    <Alert v-if="!canPay"><AlertDescription>Only the owner, admins and billing members can pay in. Ask one of them to finish this step.</AlertDescription></Alert>
    <Alert v-if="failure" variant="destructive"><AlertDescription>{{ failure }}</AlertDescription></Alert>

    <TopUpForm
      v-if="state.payment_model === 'prepaid'"
      :org="org"
      :currency="currency"
      :minimum="state.minimum_top_up ?? '1.00'"
      :can-pay="canPay"
      :local="state.simulation_available"
      title="Add funds to start"
      :intro="`Machines are charged hourly from your wallet. Smallest first top-up: ${formatMoney(state.minimum_top_up ?? '1.00', currency)}.`"
    />

    <template v-else>
      <div>
        <h1 class="text-2xl font-bold">Save a card to pay later</h1>
        <p class="mt-1.5 text-muted-foreground">Each invoice is charged to it automatically: hourly usage at the end of the invoice period, and annual plans when they start. Nothing is charged now.</p>
      </div>
      <ChoiceCards v-model="method" :options="methods" label="Payment method" />
      <div class="flex flex-col gap-2 rounded-2xl bg-muted p-4 text-sm">
        <div v-if="state.starting_credit_limit" class="flex"><span class="text-muted-foreground">Starting credit limit</span><span class="ml-auto font-mono font-semibold">{{ formatMoney(state.starting_credit_limit, currency) }}</span></div>
        <div class="flex"><span class="text-muted-foreground">Invoices</span><span class="ml-auto">charged automatically, GST included</span></div>
        <p class="border-t pt-2 text-[13px] text-muted-foreground">Charges above ₹15,000 need your approval each time (RBI rules); we'll also email a payment link. Need a higher limit? Contact us.</p>
      </div>
      <div class="flex flex-wrap items-center justify-end gap-3 border-t pt-5">
        <button type="button" class="mr-auto text-sm font-semibold text-primary hover:underline" @click="emit('switchToPrepaid')">Use a prepaid wallet instead</button>
        <Button v-if="state.simulation_available" variant="outline" class="h-11" :disabled="busy || !canPay" @click="simulate">Simulate a saved card (local only)</Button>
        <Button class="h-11 px-6" :disabled="busy || !canPay" @click="saveMethod">{{ busy ? 'Opening…' : 'Save card securely' }}</Button>
      </div>
    </template>
  </div>
</template>
