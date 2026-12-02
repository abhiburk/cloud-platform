<script setup lang="ts">
import { Wallet } from 'lucide-vue-next'
import { computed } from 'vue'
import { RouterLink } from 'vue-router'

import { useBalance } from '@/lib/billing'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/** The prepaid wallet balance in the top bar, on every page; opens Add funds. Hidden without billing access or a wallet. */
const auth = useAuth()
const org = computed(() => auth.organization?.id)
const { data: balance } = useBalance(org, computed(() => auth.can('billing.view')))
const tone = computed(() => ({
  critical: 'border-destructive/40 bg-destructive/10 text-destructive',
  low: 'border-warning bg-warning text-warning-foreground',
  ok: 'bg-card text-foreground',
})[balance.value?.level ?? 'ok'])
</script>

<template>
  <RouterLink
    v-if="balance?.wallet"
    :to="{ name: 'add-funds' }"
    class="flex h-9 shrink-0 items-center gap-2 rounded-lg border px-3 text-sm font-semibold hover:opacity-90"
    :class="tone"
    :aria-label="`Wallet balance ${formatMoney(balance.wallet.available.amount, balance.currency)}${balance.trial ? ` and ${formatMoney(balance.trial.amount, balance.trial.currency)} trial credit` : ''}${balance.level === 'ok' ? '' : ', low'}. Add funds`"
  >
    <Wallet class="size-4" aria-hidden="true" />
    <span class="font-mono">{{ formatMoney(balance.wallet.available.amount, balance.currency) }}</span>
    <span v-if="balance.trial" class="hidden rounded-full bg-success px-2 py-0.5 text-[11.5px] font-semibold text-success-foreground lg:inline">+ {{ formatMoney(balance.trial.amount, balance.trial.currency) }} trial</span>
  </RouterLink>
</template>
