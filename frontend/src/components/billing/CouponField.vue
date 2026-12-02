<script setup lang="ts">
import { Ticket, X } from 'lucide-vue-next'
import { ref, watch } from 'vue'

import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import type { CouponPreview } from '@/lib/compute'
import { formatMoney } from '@/lib/onboarding'

/**
 * "Have a coupon code?" in an order summary. `code` is the applied code (the estimate checks it with CloudBill and
 * returns `preview`); a refusal comes back as `error` and the parent clears the code. Redeemed only when the order
 * goes through, onto the account: it keeps applying for its duration.
 */
const code = defineModel<string>('code', { required: true })
const error = defineModel<string>('error', { required: true })
const props = defineProps<{ preview?: CouponPreview | null; checking?: boolean; hourly?: boolean; paidMonthly?: boolean }>()

const open = ref(false)
const draft = ref('')
watch(error, (e) => { if (e) { open.value = true } })
function apply(): void {
  error.value = ''
  code.value = draft.value.trim().toUpperCase()
}
function remove(): void {
  code.value = ''
  draft.value = ''
  open.value = false
}
const terms = (p: CouponPreview) => (p.duration === 'once' ? 'once' : p.duration === 'forever' ? 'on every invoice' : `for ${p.duration_periods} invoices`)
const when = () => (props.paidMonthly ? 'off the first instalment' : props.hourly ? 'off your monthly statement (estimate)' : 'off this order')
</script>

<template>
  <div class="text-sm">
    <div v-if="code && !error" class="flex items-start gap-3 rounded-xl border border-dashed border-primary/40 bg-accent/40 px-3 py-2.5" :class="checking ? 'opacity-60' : ''">
      <Ticket class="mt-0.5 size-4 shrink-0 text-primary" aria-hidden="true" />
      <span class="min-w-0 flex-1">
        <span class="block font-semibold"><span class="font-mono">{{ code }}</span><template v-if="preview"> · {{ preview.name }}</template></span>
        <span v-if="preview && preview.applies" class="block text-[13px] text-muted-foreground">−{{ formatMoney(preview.discount.amount, preview.discount.currency) }} {{ when() }}; applies {{ terms(preview) }}.</span>
        <span v-else-if="preview" class="block text-[13px] text-muted-foreground">Doesn't cover this order; it stays on your account for what it does cover.</span>
        <span v-else class="block text-[13px] text-muted-foreground">Checking…</span>
      </span>
      <Button variant="ghost" size="icon" class="-my-1 size-7" :aria-label="`Remove ${code}`" @click="remove"><X class="size-4" aria-hidden="true" /></Button>
    </div>
    <button v-else-if="!open" type="button" class="font-semibold text-primary hover:underline" @click="open = true">Have a coupon code?</button>
    <form v-else class="flex flex-col gap-1.5" @submit.prevent="apply">
      <label for="checkout-coupon" class="text-[13px] font-semibold">Coupon code</label>
      <div class="flex gap-2">
        <Input id="checkout-coupon" v-model="draft" maxlength="50" autocomplete="off" spellcheck="false" class="h-10 min-w-0 flex-1 font-mono uppercase" placeholder="WELCOME500" :aria-invalid="!!error" />
        <Button type="submit" variant="outline" class="h-10 bg-card shadow-none" :disabled="!draft.trim()">Apply</Button>
      </div>
      <p v-if="error" class="text-[13px] text-destructive">{{ error }}</p>
    </form>
  </div>
</template>
