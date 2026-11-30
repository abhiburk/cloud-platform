<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink } from 'vue-router'

import { Button } from '@/components/ui/button'
import { levelClass, useBalance } from '@/lib/billing'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/**
 * Dashboard: what the organization can spend, from CloudBill. Prepaid: wallet balance and Add funds. Pay later: credit
 * used of the limit. Shown once billing is set up, to members with billing access.
 */
const auth = useAuth()
const org = computed(() => auth.organization?.id)
const { data: balance } = useBalance(org, computed(() => auth.can('billing.view')))
// Bar width only (display); amounts shown are CloudBill's strings.
const usedShare = computed(() => {
  const c = balance.value?.credit
  return c?.limit && c.used ? Math.min(100, (Number(c.used.amount) / Math.max(Number(c.limit.amount), 1)) * 100) : 0
})
</script>

<template>
  <section v-if="balance" class="flex flex-wrap items-center gap-x-8 gap-y-4 rounded-[22px] border bg-card p-6">
    <template v-if="balance.wallet">
      <div class="min-w-48">
        <p class="text-[13px] text-muted-foreground">Wallet balance</p>
        <p class="font-mono text-3xl font-bold" :class="levelClass(balance.level)">{{ formatMoney(balance.wallet.available.amount, balance.currency) }}</p>
      </div>
      <p class="min-w-56 flex-1 text-[13px] text-muted-foreground">
        <template v-if="balance.level === 'critical' && balance.wallet.minimum_balance">Below {{ formatMoney(balance.wallet.minimum_balance.amount, balance.currency) }} new machines can't be created. Add funds to keep going.</template>
        <template v-else-if="balance.level === 'low'">Running low. Machines are charged hourly from this balance.</template>
        <template v-else>Machines are charged hourly from this balance.</template>
      </p>
      <Button v-if="auth.can('billing.manage')" as-child class="h-11 px-5"><RouterLink :to="{ name: 'add-funds' }">Add funds</RouterLink></Button>
    </template>
    <template v-else-if="balance.credit">
      <div class="min-w-48">
        <p class="text-[13px] text-muted-foreground">Credit available</p>
        <p class="font-mono text-3xl font-bold" :class="levelClass(balance.level)">{{ balance.credit.available ? formatMoney(balance.credit.available.amount, balance.currency) : '—' }}</p>
      </div>
      <div v-if="balance.credit.limit && balance.credit.used" class="min-w-56 flex-1">
        <div class="h-2 rounded-full bg-muted" role="img" :aria-label="`${formatMoney(balance.credit.used.amount, balance.currency)} used of ${formatMoney(balance.credit.limit.amount, balance.currency)}`">
          <div class="h-2 rounded-full" :class="balance.level === 'ok' ? 'bg-primary' : balance.level === 'low' ? 'bg-warning' : 'bg-destructive'" :style="{ width: `${usedShare}%` }" />
        </div>
        <p class="mt-2 text-[13px] text-muted-foreground">
          <span class="font-mono">{{ formatMoney(balance.credit.used.amount, balance.currency) }}</span> used of
          <span class="font-mono">{{ formatMoney(balance.credit.limit.amount, balance.currency) }}</span> · invoices are charged to your saved card
        </p>
      </div>
    </template>
  </section>
</template>
