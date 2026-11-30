<script setup lang="ts">
import { Clock, ShieldCheck } from 'lucide-vue-next'
import { ref } from 'vue'

import ChoiceCards from '@/components/forms/ChoiceCards.vue'
import FormField from '@/components/forms/FormField.vue'
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { InputOTP, InputOTPGroup, InputOTPSlot } from '@/components/ui/input-otp'
import { errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { onboardingApi, scrollToTop, type OnboardingState } from '@/lib/onboarding'

/** Identity check (step 4). The details go to the verification provider; only the result is kept and sent to CloudBill. */
const props = defineProps<{ org: string; state: OnboardingState }>()
const emit = defineEmits<{ done: [OnboardingState] }>()

const method = ref<'pan' | 'aadhaar_otp' | null>(props.state.customer_type === 'individual' ? 'aadhaar_otp' : 'pan')
const pan = ref('')
const otp = ref('')
const errors = ref<FieldErrors>({})
const failure = ref('')
const busy = ref(false)

const methods = [
  { value: 'pan' as const, title: 'PAN', hint: 'Instant check against the legal name' },
  { value: 'aadhaar_otp' as const, title: 'Aadhaar OTP', hint: 'For individuals · OTP on the linked mobile' },
]

async function submit(): Promise<void> {
  busy.value = true
  errors.value = {}
  failure.value = ''
  try {
    emit('done', await onboardingApi.verify(props.org, method.value === 'pan' ? { method: 'pan', pan: pan.value } : { method: 'aadhaar_otp', otp: otp.value }))
    pan.value = ''
    otp.value = ''
  } catch (error) {
    errors.value = fieldErrors(error) ?? {}
    if (!Object.keys(errors.value).length) failure.value = errorMessage(error)
    scrollToTop()
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div v-if="state.next === 'verification_pending'" class="flex flex-col items-start gap-3">
    <span class="flex size-13 items-center justify-center rounded-2xl bg-secondary text-primary"><Clock class="size-6" aria-hidden="true" /></span>
    <h1 class="text-2xl font-bold">We're checking your details</h1>
    <p class="max-w-lg text-muted-foreground">This usually takes a few minutes. We'll email you when it's done; you can close this page. This page updates by itself.</p>
  </div>

  <form v-else class="flex flex-col gap-6" novalidate @submit.prevent="submit">
    <div>
      <h1 class="text-2xl font-bold">Verify your identity</h1>
      <p class="mt-1.5 text-muted-foreground">Required before your account can run machines. We keep only the result, never your PAN or Aadhaar number.</p>
    </div>
    <Alert v-if="state.verification?.status === 'rejected'" variant="destructive">
      <AlertTitle>We couldn't verify you</AlertTitle>
      <AlertDescription>{{ state.verification.note ?? 'The details could not be confirmed.' }} Try again, or use another method.</AlertDescription>
    </Alert>
    <Alert v-if="failure" variant="destructive"><AlertDescription>{{ failure }}</AlertDescription></Alert>

    <ChoiceCards v-model="method" :options="methods" label="Verification method" />

    <FormField v-if="method === 'pan'" id="pan" label="PAN" :error="errors.pan" hint="10 characters, as printed on the PAN card.">
      <Input id="pan" v-model="pan" placeholder="AABCG1234M" autocomplete="off" class="h-10 max-w-xs font-mono tracking-widest uppercase" :aria-invalid="!!errors.pan" />
    </FormField>
    <FormField v-else id="otp" label="OTP from Aadhaar" :error="errors.otp" hint="Sent to the mobile number linked to your Aadhaar.">
      <InputOTP v-model="otp" :maxlength="6" inputmode="numeric" aria-label="Aadhaar OTP">
        <InputOTPGroup><InputOTPSlot v-for="i in 6" :key="i" :index="i - 1" class="size-11 font-mono text-lg" /></InputOTPGroup>
      </InputOTP>
    </FormField>

    <p v-if="state.simulation_available" class="rounded-lg border border-dashed px-3 py-2 text-[13px] text-muted-foreground">
      Local development uses a simulated provider: a PAN ending in <code>X</code> is rejected, ending in <code>P</code> goes to review, anything else passes.
      OTP <code>000000</code> fails, <code>111111</code> goes to review.
    </p>

    <div class="flex items-center gap-3 rounded-xl bg-muted p-3.5 text-[13px] text-muted-foreground">
      <ShieldCheck class="size-5 shrink-0 text-primary" aria-hidden="true" />Checked by our verification partner. Takes a few seconds.
    </div>
    <div class="flex justify-end border-t pt-5">
      <Button type="submit" class="h-11 px-6" :disabled="busy || (method === 'pan' ? pan.length < 10 : otp.length < 6)">{{ busy ? 'Checking…' : 'Verify' }}</Button>
    </div>
  </form>
</template>
