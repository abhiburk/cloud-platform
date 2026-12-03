<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Check } from 'lucide-vue-next'
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { toast } from 'vue-sonner'

import BrandMark from '@/components/brand/BrandMark.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { onboardingApi, stepsFor, type OnboardingState } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

import BillingDetailsStep from './BillingDetailsStep.vue'
import FundingStep from './FundingStep.vue'
import OutcomeStep from './OutcomeStep.vue'
import VerificationStep from './VerificationStep.vue'

/**
 * Onboarding after the organization exists (docs/ONBOARDING_JOURNEY.md): billing details → identity check when
 * required → add funds or save a card → ready. The step shown is the server's `next`, which follows CloudBill's
 * readiness; the list on the left is what this customer will go through.
 */
const auth = useAuth()
const route = useRoute()
const router = useRouter()
const queries = useQueryClient()
const org = computed(() => auth.organization!)

const confirming = ref<'top-up' | 'payment-method' | null>(route.query.returned === 'top-up' || route.query.returned === 'payment-method' ? route.query.returned : null)
const timedOut = ref(false)
const choices = ref<{ type: string | null; model: string | null }>({ type: 'business', model: null })

const { data: requirements, error: requirementsError } = useQuery({ queryKey: computed(() => ['billing-requirements', org.value.id]), queryFn: () => onboardingApi.requirements(org.value.id), staleTime: 60 * 60 * 1000 })
const { data: state, error: stateError } = useQuery({
  queryKey: computed(() => ['onboarding', org.value.id]),
  queryFn: () => onboardingApi.state(org.value.id),
  // Waiting on someone else (payment confirmation, review): ask again every 3 seconds.
  refetchInterval: (q) => (confirming.value || ['checking', 'verification_pending', 'approval'].includes(q.state.data?.next ?? '') ? 3000 : false),
})
const loadError = computed(() => requirementsError.value ?? stateError.value)

// Back from a hosted page: wait for CloudBill's confirmation; the return alone proves nothing. CloudBill asks the
// payment provider before sending the payer back, so a paid checkout normally shows up within seconds; after 20
// seconds the customer chooses: try again (failed or cancelled) or keep waiting (polling goes on either way).
let giveUp: ReturnType<typeof setTimeout> | undefined
function wait(): void {
  timedOut.value = false
  clearTimeout(giveUp)
  giveUp = setTimeout(() => { timedOut.value = true }, 20_000)
}
if (confirming.value) wait()
onBeforeUnmount(() => clearTimeout(giveUp))
function tryAgain(): void {
  confirming.value = null
  timedOut.value = false
  clearTimeout(giveUp)
  router.replace({ query: {} })
}
watch(state, (s) => {
  // Setup is done once: a later empty wallet is topped up from Billing, not here.
  if (s?.onboarded && !confirming.value) {
    router.replace(s.readiness_reason === 'awaiting_top_up' ? { name: 'add-funds' } : { name: 'dashboard' })
    return
  }
  if (confirming.value && s && !['add_funds', 'payment_method', 'checking'].includes(s.next)) {
    confirming.value = null
    clearTimeout(giveUp)
    router.replace({ query: {} })
  }
})

const type = computed(() => state.value?.customer_type ?? choices.value.type)
const model = computed(() => state.value?.payment_model ?? choices.value.model)
const steps = computed(() => stepsFor(requirements.value, type.value, model.value))
const current = computed(() => {
  const next = state.value?.next ?? 'billing_details'
  const key = next === 'verification_pending' ? 'verification' : next === 'postpaid_rejected' ? 'approval' : next === 'paused' ? 'billing_details' : next
  return steps.value.findIndex((s) => s.key === key)
})

function update(next: OnboardingState): void {
  queries.setQueryData(['onboarding', org.value.id], next)
  if (next.next === 'ready') toast.success('Your account is ready for service')
}
async function switchToPrepaid(): Promise<void> {
  try {
    update(await onboardingApi.paymentModel(org.value.id, 'prepaid'))
  } catch (error) {
    toast.error(errorMessage(error))
  }
}
async function signOut(): Promise<void> {
  await auth.signOut()
  await router.push({ name: 'sign-in' })
}
</script>

<template>
  <div class="flex min-h-svh flex-col bg-background">
    <header class="flex items-center gap-3 border-b bg-card px-4 py-3 sm:px-6 sm:py-3.5">
      <BrandMark show-name />
      <span class="ml-auto truncate text-sm text-muted-foreground"><span class="hidden sm:inline">{{ auth.user?.email }} · </span><button type="button" class="font-semibold text-primary hover:underline" @click="signOut">Sign out</button></span>
    </header>

    <div class="mx-auto flex w-full max-w-[1180px] flex-1 flex-wrap items-start gap-4 px-3 py-4 sm:px-5 sm:py-8 lg:gap-7">
      <!-- Phones and tablets: one compact header with the current step, a segmented bar and what comes next. -->
      <nav aria-label="Set-up progress" class="w-full rounded-2xl border bg-card p-4 lg:hidden">
        <div class="flex items-baseline gap-2">
          <span class="text-[13px] font-semibold text-primary">Step {{ Math.max(current, 0) + 1 }} of {{ steps.length }}</span>
          <span class="truncate text-[13px] text-muted-foreground">· {{ org.name }}</span>
        </div>
        <p class="mt-0.5 text-lg font-bold" aria-current="step">{{ steps[Math.max(current, 0)]?.title }}</p>
        <div class="mt-3 flex gap-1.5" aria-hidden="true">
          <span v-for="(step, i) in steps" :key="step.key" class="h-1.5 flex-1 rounded-full" :class="i < current || state?.next === 'ready' ? 'bg-primary' : i === current ? 'bg-primary/50' : 'bg-border'" />
        </div>
        <p v-if="steps[current + 1]" class="mt-2.5 text-[13px] text-muted-foreground">Next: <span class="font-medium text-foreground">{{ steps[current + 1]!.title }}</span> · {{ steps[current + 1]!.hint }}</p>
      </nav>

      <!-- Laptops: the full step list on the left. -->
      <nav aria-label="Set-up steps" class="hidden w-72 flex-col gap-1 lg:flex">
        <p class="mb-1 text-[13px] text-muted-foreground">{{ org.name }} · step {{ Math.max(current, 0) + 1 }} of {{ steps.length }}</p>
        <div class="mb-3 h-1.5 rounded-full bg-border"><div class="h-1.5 rounded-full bg-primary transition-all" :style="{ width: `${((Math.max(current, 0) + 1) / steps.length) * 100}%` }" /></div>
        <div
          v-for="(step, i) in steps"
          :key="step.key"
          class="flex items-center gap-3 rounded-xl border px-3 py-2.5"
          :class="i === current ? 'border-border bg-card' : 'border-transparent'"
          :aria-current="i === current ? 'step' : undefined"
        >
          <span
            class="flex size-7 shrink-0 items-center justify-center rounded-full font-mono text-[13px] font-semibold"
            :class="i < current || state?.next === 'ready' ? 'bg-primary text-primary-foreground' : i === current ? 'border-2 border-primary bg-accent text-accent-foreground' : 'bg-border text-muted-foreground'"
          >
            <Check v-if="i < current || state?.next === 'ready'" class="size-4" aria-hidden="true" /><template v-else>{{ i + 1 }}</template>
          </span>
          <span><span class="block text-sm font-semibold">{{ step.title }}</span><span class="block text-xs text-muted-foreground">{{ step.hint }}</span></span>
        </div>
      </nav>

      <main class="min-w-0 flex-[999_1_520px] rounded-3xl border bg-card p-5 sm:p-8">
        <Alert v-if="loadError" variant="destructive"><AlertDescription>{{ errorMessage(loadError) }} Reload the page to try again.</AlertDescription></Alert>
        <div v-else-if="!state || !requirements" class="flex flex-col gap-4" aria-busy="true"><Skeleton class="h-8 w-1/2" /><Skeleton class="h-4 w-3/4" /><Skeleton class="h-40 w-full" /></div>

        <OutcomeStep
          v-else-if="confirming || ['checking', 'approval', 'postpaid_rejected', 'blocked', 'ready', 'paused'].includes(state.next)"
          :state="state"
          :confirming="confirming"
          :timed-out="timedOut"
          @switch-to-prepaid="switchToPrepaid"
          @try-again="tryAgain"
          @keep-waiting="wait"
        />

        <template v-else-if="state.next === 'billing_details'">
          <BillingDetailsStep
            v-if="auth.can('billing.details')"
            :org="org.id"
            :requirements="requirements"
            :email="auth.user?.email ?? ''"
            :organization-name="org.name"
            @choices="(t, m) => (choices = { type: t, model: m })"
            @done="update"
          />
          <Alert v-else><AlertDescription>The billing profile is entered by the organization's owner or a billing member. Ask them to finish setting up.</AlertDescription></Alert>
        </template>

        <template v-else-if="state.next === 'verification' || state.next === 'verification_pending'">
          <VerificationStep v-if="auth.can('billing.details')" :org="org.id" :state="state" @done="update" />
          <Alert v-else><AlertDescription>The identity check is done by the organization's owner or a billing member.</AlertDescription></Alert>
        </template>

        <FundingStep v-else :org="org.id" :state="state" :can-pay="auth.can('billing.manage')" @done="update" @switch-to-prepaid="switchToPrepaid" />
      </main>
    </div>
  </div>
</template>
