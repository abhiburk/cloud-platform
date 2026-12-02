<script setup lang="ts">
import { computed, ref } from 'vue'

import FormField from '@/components/forms/FormField.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { errorMessage, fieldErrors } from '@/lib/api'
import { daysAt } from '@/lib/money'
import { formatMoney, onboardingApi, scrollToTop, type Money } from '@/lib/onboarding'

/**
 * Choose an amount, see CloudBill's amount + tax = total, then pay on CloudBill's secure page. Used for the first
 * top-up (onboarding) and later ones (Billing → Add funds); figures are CloudBill's, never computed here.
 */
const props = defineProps<{ org: string; currency: string; minimum: string; canPay: boolean; local?: boolean; title: string; intro: string; daily?: string | null }>()
const emit = defineEmits<{ paying: [total: Money] }>()

// Chips: the minimum, then round amounts above it (compared as numbers only to pick chips, never to charge).
const chips = computed(() => [...new Set([props.minimum, '2000.00', '5000.00', '10000.00'])].filter((a) => Number(a) >= Number(props.minimum)))
const amount = ref(chips.value[1] ?? chips.value[0] ?? '')
// With the running cost a day (prepaid), what each amount adds: "+8 days".
const adds = (a: string) => { const d = daysAt(a, props.daily); return d === null ? null : d === 0 ? 'under a day' : `+${d} day${d === 1 ? '' : 's'}` }
const other = ref('')
const chosen = computed(() => (amount.value === 'other' ? other.value.trim() : amount.value))
const quote = ref<{ url: string; amount: Money; tax: Money | null; total: Money } | null>(null)
const failure = ref('')
const busy = ref(false)

async function review(): Promise<void> {
  busy.value = true
  failure.value = ''
  try {
    quote.value = await onboardingApi.topUpLink(props.org, chosen.value)
  } catch (error) {
    failure.value = (fieldErrors(error) && Object.values(fieldErrors(error)!)[0]) || errorMessage(error)
    scrollToTop()
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <Alert v-if="failure" variant="destructive"><AlertDescription>{{ failure }}</AlertDescription></Alert>
    <div>
      <h1 class="text-2xl font-bold">{{ quote ? 'Review your top-up' : title }}</h1>
      <p class="mt-1.5 text-muted-foreground">{{ intro }}</p>
    </div>

    <template v-if="!quote">
      <div role="radiogroup" aria-label="Amount" class="grid grid-cols-2 gap-2.5 sm:grid-cols-5">
        <button
          v-for="chip in [...chips, 'other']"
          :key="chip"
          type="button"
          role="radio"
          :aria-checked="amount === chip"
          class="flex min-h-12 flex-col items-center justify-center rounded-xl border px-2 py-2 transition-colors"
          :class="amount === chip ? 'border-primary bg-accent text-accent-foreground ring-1 ring-primary' : 'bg-card hover:bg-muted'"
          @click="amount = chip"
        ><span class="font-mono text-[15px]">{{ chip === 'other' ? 'Other' : formatMoney(chip, currency).replace('.00', '') }}</span><span v-if="chip !== 'other' && adds(chip)" class="text-[11.5px] text-muted-foreground">{{ adds(chip) }}</span></button>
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
      <p v-if="local" class="rounded-lg border border-dashed px-3 py-2 text-[13px] text-muted-foreground">
        Local development: the page uses Razorpay test mode (card 4111 1111 1111 1111, any future expiry and CVV, or UPI success@razorpay).
        It confirms with Razorpay when you come back, so no webhook is needed.
      </p>
      <div class="flex flex-wrap justify-end gap-3 border-t pt-5">
        <Button variant="ghost" class="h-11" @click="quote = null">Change amount</Button>
        <Button as="a" :href="quote.url" class="h-11 px-6" @click="emit('paying', quote.total)">Pay {{ formatMoney(quote.total.amount, quote.total.currency) }} securely</Button>
      </div>
    </template>
  </div>
</template>
