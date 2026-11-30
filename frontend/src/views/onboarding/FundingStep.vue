<script setup lang="ts">
import { computed, ref } from 'vue'

import ChoiceCards from '@/components/forms/ChoiceCards.vue'
import FormField from '@/components/forms/FormField.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { errorMessage, fieldErrors } from '@/lib/api'
import { formatMoney, onboardingApi, scrollToTop, type Money, type OnboardingState } from '@/lib/onboarding'

/**
 * Paying in (step 5): a wallet top-up for prepaid, or saving a card / UPI AutoPay for pay later. Both happen on
 * CloudBill's secure pages; amounts, GST and totals are CloudBill's figures, never computed here.
 */
const props = defineProps<{ org: string; state: OnboardingState; canPay: boolean }>()
const emit = defineEmits<{ done: [OnboardingState]; switchToPrepaid: [] }>()

const currency = computed(() => props.state.currency ?? 'INR')
const minimum = computed(() => props.state.minimum_top_up ?? '1.00')
// Chips: the minimum, then round amounts above it (whole numbers compared as numbers only to pick chips, never to charge).
const chips = computed(() => [...new Set([minimum.value, '2000.00', '5000.00', '10000.00'])].filter((a) => Number(a) >= Number(minimum.value)))
const amount = ref(chips.value[1] ?? chips.value[0] ?? '')
const other = ref('')
const chosen = computed(() => (amount.value === 'other' ? other.value.trim() : amount.value))
const quote = ref<{ url: string; amount: Money; tax: Money | null; total: Money } | null>(null)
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
const review = () => attempt(async () => { quote.value = await onboardingApi.topUpLink(props.org, chosen.value) })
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

    <template v-if="state.payment_model === 'prepaid'">
      <div>
        <h1 class="text-2xl font-bold">{{ quote ? 'Review your top-up' : 'Add funds to start' }}</h1>
        <p class="mt-1.5 text-muted-foreground">Machines are charged hourly from your wallet. Smallest first top-up: {{ formatMoney(minimum, currency) }}.</p>
      </div>

      <template v-if="!quote">
        <div role="radiogroup" aria-label="Amount" class="grid grid-cols-2 gap-2.5 sm:grid-cols-5">
          <button
            v-for="chip in [...chips, 'other']"
            :key="chip"
            type="button"
            role="radio"
            :aria-checked="amount === chip"
            class="h-12 rounded-xl border font-mono text-[15px] transition-colors"
            :class="amount === chip ? 'border-primary bg-accent text-accent-foreground ring-1 ring-primary' : 'bg-card hover:bg-muted'"
            @click="amount = chip"
          >{{ chip === 'other' ? 'Other' : formatMoney(chip, currency).replace('.00', '') }}</button>
        </div>
        <FormField v-if="amount === 'other'" id="other-amount" label="Amount" :hint="`At least ${formatMoney(minimum, currency)}`">
          <Input id="other-amount" v-model="other" inputmode="decimal" placeholder="3000" class="h-10 max-w-48 font-mono" />
        </FormField>
        <p class="text-[13px] text-muted-foreground">Tax is added at checkout where it applies. You'll see the exact total before you pay.</p>
        <div class="flex flex-wrap justify-end gap-3 border-t pt-5">
          <Button class="h-11 px-6" :disabled="busy || !canPay || !chosen" @click="review">{{ busy ? 'Preparing…' : 'Continue to payment' }}</Button>
        </div>
      </template>

      <template v-else>
        <div class="flex flex-col gap-2 rounded-2xl bg-muted p-4 text-sm">
          <div class="flex"><span class="text-muted-foreground">Wallet credit</span><span class="ml-auto font-mono">{{ formatMoney(quote.amount.amount, quote.amount.currency) }}</span></div>
          <div v-if="quote.tax && quote.tax.amount !== '0.00'" class="flex"><span class="text-muted-foreground">{{ quote.tax.currency === 'INR' ? 'GST' : 'Tax' }}</span><span class="ml-auto font-mono">{{ formatMoney(quote.tax.amount, quote.tax.currency) }}</span></div>
          <div class="flex border-t pt-2 font-bold"><span>You pay</span><span class="ml-auto font-mono">{{ formatMoney(quote.total.amount, quote.total.currency) }}</span></div>
        </div>
        <p class="text-[13px] text-muted-foreground">You'll pay on a secure page with UPI, card or net banking, and get a tax invoice by email. The link is valid for 24 hours.</p>
        <p v-if="state.simulation_available" class="rounded-lg border border-dashed px-3 py-2 text-[13px] text-muted-foreground">
          Local development: the page uses Razorpay test mode (card 4111 1111 1111 1111, any future expiry and CVV, or UPI success@razorpay).
          It confirms with Razorpay when you come back, so no webhook is needed.
        </p>
        <div class="flex flex-wrap justify-end gap-3 border-t pt-5">
          <Button variant="ghost" class="h-11" @click="quote = null">Change amount</Button>
          <Button as="a" :href="quote.url" class="h-11 px-6">Pay {{ formatMoney(quote.total.amount, quote.total.currency) }} securely</Button>
        </div>
      </template>
    </template>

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
