<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { BellRing } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import { toast } from 'vue-sonner'

import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { useBalance } from '@/lib/billing'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/**
 * When to hear that the wallet is running low: billing members get it in the inbox and by email (as each chose in
 * Notifications), and the top bar turns amber. By default at twice the minimum balance.
 */
const auth = useAuth()
const queries = useQueryClient()
const org = computed(() => auth.organization?.id)
const { data: balance } = useBalance(org, computed(() => auth.can('billing.view')))
const wallet = computed(() => balance.value?.wallet ?? null)
const amount = ref('')
watch(wallet, (w) => { amount.value = w?.low_balance_threshold_custom ? Number(w.low_balance_threshold?.amount ?? 0).toString() : '' }, { immediate: true })
const error = ref('')
const busy = ref(false)
async function save(value: string | null): Promise<void> {
  busy.value = true
  error.value = ''
  try {
    const next = (await api.put(`/api/v1/organizations/${org.value}/billing/low-balance-alert`, { amount: value })).data.data
    queries.setQueryData(['billing-balance', org.value], next)
    await queries.invalidateQueries({ queryKey: ['billing-balance', org.value] })
    toast.success(value === null ? 'Back to the default alert' : 'Alert saved')
  } catch (e) {
    error.value = fieldErrors(e)?.amount ?? errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section v-if="wallet" class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
    <div class="flex items-start gap-3">
      <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-warning text-warning-foreground"><BellRing class="size-5" aria-hidden="true" /></span>
      <div>
        <h2 class="font-bold">Low balance alert</h2>
        <p class="text-[13px] text-muted-foreground">
          We tell your billing members when the wallet drops below
          <strong class="font-mono text-foreground">{{ wallet.low_balance_threshold ? formatMoney(wallet.low_balance_threshold.amount, wallet.low_balance_threshold.currency) : '—' }}</strong>
          <template v-if="!wallet.low_balance_threshold_custom"> (the default: twice the minimum balance)</template>.
          Who hears it and how: <RouterLink :to="{ name: 'account', params: { tab: 'notifications' } }" class="font-semibold text-primary hover:underline">Notifications</RouterLink>.
        </p>
      </div>
    </div>
    <form v-if="auth.can('billing.manage')" class="flex flex-wrap items-start gap-2" @submit.prevent="save(amount.trim() || null)">
      <div class="flex min-w-0 flex-[1_1_220px] flex-col gap-1">
        <label for="low-balance" class="text-sm font-semibold">Alert me below</label>
        <Input id="low-balance" v-model="amount" inputmode="decimal" class="h-10 font-mono" :placeholder="wallet.low_balance_threshold?.amount ?? ''" :aria-invalid="!!error" />
        <p v-if="error" class="text-[13px] text-destructive">{{ error }}</p>
        <p v-else-if="wallet.minimum_balance" class="text-[12px] text-muted-foreground">More than the minimum balance, {{ formatMoney(wallet.minimum_balance.amount, wallet.minimum_balance.currency) }}: below that, service stops.</p>
      </div>
      <Button type="submit" class="mt-6 h-10" :disabled="busy || !amount.trim()">Save</Button>
      <Button v-if="wallet.low_balance_threshold_custom" type="button" variant="outline" class="mt-6 h-10" :disabled="busy" @click="save(null)">Use default</Button>
    </form>
  </section>
</template>
