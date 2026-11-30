<script setup lang="ts">
import { AlertTriangle, Ban, CheckCircle2, Clock, Loader2 } from 'lucide-vue-next'
import { computed } from 'vue'
import { RouterLink } from 'vue-router'

import { Button } from '@/components/ui/button'
import { formatMoney, type OnboardingState } from '@/lib/onboarding'

/** Screens that wait or finish: confirming a payment, review, rejection, blocked, ready. */
const props = defineProps<{ state: OnboardingState; confirming: 'top-up' | 'payment-method' | null; timedOut: boolean }>()
const emit = defineEmits<{ switchToPrepaid: []; tryAgain: []; keepWaiting: [] }>()
const kind = computed(() => (props.confirming ? (props.timedOut ? 'not_confirmed' : 'confirming') : props.state.next))
</script>

<template>
  <div class="flex flex-col items-start gap-4">
    <template v-if="kind === 'confirming' || kind === 'checking'">
      <Loader2 class="size-12 animate-spin text-primary" aria-hidden="true" />
      <h1 class="text-2xl font-bold" aria-live="polite">{{ confirming === 'payment-method' ? 'Confirming your card…' : 'Confirming your payment…' }}</h1>
      <p class="max-w-lg text-muted-foreground">We're waiting for the confirmation. This page moves on by itself, usually within a few seconds.</p>
    </template>
    <template v-else-if="kind === 'not_confirmed'">
      <span class="flex size-13 items-center justify-center rounded-2xl bg-warning text-warning-foreground"><AlertTriangle class="size-6" aria-hidden="true" /></span>
      <h1 class="text-2xl font-bold" aria-live="polite">{{ confirming === 'payment-method' ? "Your card isn't confirmed yet" : "Your payment isn't confirmed yet" }}</h1>
      <p class="max-w-lg text-muted-foreground">
        If the payment failed or you closed the page, try again.
        <strong class="font-semibold text-foreground">If money has already left your account, don't pay again:</strong>
        it shows up here as soon as your bank confirms it, and we'll email you when your account is ready.
      </p>
      <div class="flex flex-wrap gap-3">
        <Button class="h-11" @click="emit('tryAgain')">Try again</Button>
        <Button variant="outline" class="h-11" @click="emit('keepWaiting')">Keep waiting</Button>
      </div>
    </template>
    <template v-else-if="kind === 'paused'">
      <span class="flex size-13 items-center justify-center rounded-2xl bg-secondary text-primary"><Clock class="size-6" aria-hidden="true" /></span>
      <h1 class="text-2xl font-bold">Sign-ups are paused for a moment</h1>
      <p class="max-w-lg text-muted-foreground">We can't set up new billing accounts right now. Our team has been alerted. Your account is saved, so please come back a little later and continue from here.</p>
    </template>
    <template v-else-if="kind === 'approval'">
      <span class="flex size-13 items-center justify-center rounded-2xl bg-warning text-warning-foreground"><Clock class="size-6" aria-hidden="true" /></span>
      <h1 class="text-2xl font-bold">We're reviewing your account</h1>
      <p class="max-w-lg text-muted-foreground">Pay-later accounts get a quick check by our team, usually within one business day. We'll email you when it's done.</p>
      <Button variant="outline" class="h-11" @click="emit('switchToPrepaid')">Start now with a prepaid wallet</Button>
    </template>
    <template v-else-if="kind === 'postpaid_rejected'">
      <h1 class="text-2xl font-bold">Pay later isn't available for your account yet</h1>
      <p class="max-w-lg text-muted-foreground">You can start right away with a prepaid wallet and ask again later.</p>
      <Button class="h-11" @click="emit('switchToPrepaid')">Continue with a prepaid wallet</Button>
    </template>
    <template v-else-if="kind === 'blocked'">
      <span class="flex size-13 items-center justify-center rounded-2xl bg-destructive/10 text-destructive"><Ban class="size-6" aria-hidden="true" /></span>
      <h1 class="text-2xl font-bold">Your billing account is on hold</h1>
      <p class="max-w-lg text-muted-foreground">Please contact support so we can sort it out.</p>
    </template>
    <template v-else-if="kind === 'ready'">
      <span class="flex size-13 items-center justify-center rounded-2xl bg-success text-success-foreground"><CheckCircle2 class="size-7" aria-hidden="true" /></span>
      <h1 class="text-2xl font-bold">You're ready to launch</h1>
      <p class="max-w-lg text-muted-foreground">
        Your account is ready for service.
        <template v-if="state.payment_model === 'postpaid' && state.starting_credit_limit">Credit limit {{ formatMoney(state.starting_credit_limit, state.currency ?? 'INR') }}; invoices are charged to your card.</template>
      </p>
      <div class="grid w-full gap-3 sm:grid-cols-3">
        <RouterLink to="/" class="rounded-2xl border border-primary/30 bg-accent p-4"><span class="block font-semibold">Go to dashboard</span><span class="block text-[13px] text-muted-foreground">machines arrive in the next step</span></RouterLink>
        <RouterLink :to="{ name: 'security' }" class="rounded-2xl border bg-card p-4 hover:bg-muted"><span class="block font-semibold">Turn on two-step sign-in</span><span class="block text-[13px] text-muted-foreground">protect your organization</span></RouterLink>
        <RouterLink :to="{ name: 'team' }" class="rounded-2xl border bg-card p-4 hover:bg-muted"><span class="block font-semibold">Invite your team</span><span class="block text-[13px] text-muted-foreground">admins, billing, members</span></RouterLink>
      </div>
    </template>
  </div>
</template>
