<script setup lang="ts">
import { computed, ref, watch } from 'vue'

import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import type { Commitment } from '@/lib/billing'
import { cycleLabel, earlyTerminationText, unitShort, type BillingCycle, type CyclePrices, type PaidMonthlyRules } from '@/lib/compute'
import { dateText } from '@/lib/dates'
import { formatMoney } from '@/lib/onboarding'

/**
 * Change how a volume or network is billed: hourly, monthly, yearly (upfront or paid monthly where CloudBill offers it),
 * now or when its term ends. During a year paid monthly the change waits for the year's end.
 */
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{ name: string; cycle: BillingCycle; paidMonthly: boolean; prices: CyclePrices | undefined; rules?: PaidMonthlyRules | null;
  commitment?: Commitment | null; unitNote?: string; busy?: boolean; error?: string }>()
const emit = defineEmits<{ change: [cycle: BillingCycle, paidMonthly: boolean, timing: 'now' | 'term_end'] }>()

type Choice = BillingCycle | 'annual_monthly'
const current = computed<Choice>(() => (props.paidMonthly ? 'annual_monthly' : props.cycle))
const choice = ref<Choice>('hourly')
const timing = ref<'now' | 'term_end'>('term_end')
watch(open, (o) => { if (o) { choice.value = current.value; timing.value = 'term_end' } })
const choices = computed(() => {
  const list: Choice[] = (['hourly', 'monthly', 'annual'] as const).filter((c) => props.prices?.[c])
  if (props.prices?.annual && props.rules) list.push('annual_monthly')
  return props.commitment ? list.filter((c) => c !== 'annual') : list
})
const label = (c: Choice) => (c === 'annual_monthly' ? 'Yearly, paid monthly' : cycleLabel[c])
const price = (c: Choice) => props.prices?.[c === 'annual_monthly' ? 'annual' : c]
// Starting to pay monthly is now; a fixed term can change now or when it ends; a year paid monthly only when it ends.
const showTiming = computed(() => props.cycle !== 'hourly' && choice.value !== current.value && choice.value !== 'annual_monthly' && !props.commitment)
function submit(): void {
  const cycle: BillingCycle = choice.value === 'annual_monthly' ? 'annual' : choice.value
  const when = props.commitment ? 'term_end' : showTiming.value ? timing.value : 'now'
  emit('change', cycle, choice.value === 'annual_monthly', when)
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent class="sm:max-w-lg">
      <DialogHeader>
        <DialogTitle>Change billing for {{ name }}</DialogTitle>
        <DialogDescription>Hourly, a fixed monthly or yearly price, or a year paid monthly. Prices before tax{{ unitNote ? `, ${unitNote}` : '' }}.</DialogDescription>
      </DialogHeader>
      <p v-if="!prices" class="text-sm text-muted-foreground">Loading prices…</p>
      <div v-else role="radiogroup" aria-label="Billing" class="grid gap-2">
        <button v-for="c in choices" :key="c" type="button" role="radio" :aria-checked="choice === c" class="flex items-center gap-3 rounded-xl border p-3 text-left"
          :class="choice === c ? 'border-primary bg-accent ring-1 ring-primary' : 'hover:bg-muted'" @click="choice = c">
          <span class="font-semibold">{{ label(c) }}</span>
          <span v-if="c === current" class="text-[13px] text-muted-foreground">current</span>
          <span v-if="price(c)" class="ml-auto text-right font-mono">{{ formatMoney(price(c)!.amount.amount, price(c)!.amount.currency) }}/{{ unitShort[price(c)!.unit] ?? price(c)!.unit }}
            <span v-if="c === 'annual_monthly'" class="block font-sans text-[12px] text-muted-foreground">in 12 instalments</span></span>
        </button>
      </div>
      <p v-if="choice === 'annual_monthly' && choice !== current" class="text-[13px] text-muted-foreground">You commit to a year. {{ earlyTerminationText(rules) }}</p>
      <p v-if="commitment && choice !== current" class="text-[13px] text-muted-foreground">
        Paid monthly for a year<template v-if="commitment.term"> until {{ dateText(commitment.term.end) }}</template>: the change happens when that year ends.
      </p>
      <div v-if="showTiming" role="radiogroup" aria-label="When" class="grid gap-2 sm:grid-cols-2">
        <button v-for="w in (['term_end', 'now'] as const)" :key="w" type="button" role="radio" :aria-checked="timing === w" class="rounded-xl border p-3 text-left text-sm"
          :class="timing === w ? 'border-primary bg-accent ring-1 ring-primary' : 'hover:bg-muted'" @click="timing = w">
          <span class="block font-semibold">{{ w === 'term_end' ? 'When this term ends' : 'Now' }}</span>
          <span class="text-[12px] text-muted-foreground">{{ w === 'term_end' ? 'Use the term you paid for; the next one isn\'t charged.' : 'Unused time of this term is credited back.' }}</span>
        </button>
      </div>
      <p v-if="error" class="text-sm font-medium text-destructive">{{ error }}</p>
      <DialogFooter>
        <Button type="button" variant="outline" @click="open = false">Cancel</Button>
        <Button :disabled="busy || choice === current" @click="submit">{{ busy ? 'Changing…' : 'Change billing' }}</Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>
