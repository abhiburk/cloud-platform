<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Target } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import { toast } from 'vue-sonner'

import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/**
 * The monthly budget (CloudBill keeps it): this month's spend against it, and the shares at which billing members hear
 * about it — once a month each. It only warns: nothing is stopped.
 */
interface Budget { amount: { amount: string; currency: string } | null; thresholds: string[]; spend: { amount: string; currency: string } }
const auth = useAuth()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
const { data: budget } = useQuery({ queryKey: computed(() => ['billing-budget', org.value]), queryFn: async () => (await api.get<{ data: Budget }>(`/api/v1/organizations/${org.value}/billing/budget`)).data.data,
  enabled: computed(() => auth.can('billing.view')) })
const SHARES = [50, 80, 100]
const amount = ref('')
const shares = ref<number[]>([...SHARES])
watch(budget, (b) => {
  amount.value = b?.amount ? Number(b.amount.amount).toString() : ''
  shares.value = b?.amount ? b.thresholds.map((t) => Math.round(Number(t) * 100)) : [...SHARES]
}, { immediate: true })
// Shown as a whole percent; the money stays exact (CloudBill's figures).
const used = computed(() => (budget.value?.amount ? Math.round((Number(budget.value.spend.amount) / Number(budget.value.amount.amount)) * 100) : 0))
const editing = ref(false)
const busy = ref(false)
const error = ref('')
function toggle(p: number): void { shares.value = shares.value.includes(p) ? shares.value.filter((x) => x !== p) : [...shares.value, p].sort((a, b) => a - b) }
async function save(value: string | null): Promise<void> {
  busy.value = true
  error.value = ''
  try {
    const next = (await api.put<{ data: Budget }>(`/api/v1/organizations/${org.value}/billing/budget`, value === null ? { amount: null } : { amount: value, thresholds: shares.value })).data.data
    queries.setQueryData(['billing-budget', org.value], next)
    editing.value = false
    toast.success(value === null ? 'Budget removed' : 'Budget saved')
  } catch (e) {
    error.value = fieldErrors(e)?.amount ?? fieldErrors(e)?.thresholds ?? errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section v-if="budget" class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
    <div class="flex flex-wrap items-start gap-3">
      <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-secondary text-primary"><Target class="size-5" aria-hidden="true" /></span>
      <div class="min-w-0 flex-1">
        <h2 class="font-bold">Monthly budget</h2>
        <p class="text-[13px] text-muted-foreground">
          <template v-if="budget.amount">Billing members hear at {{ budget.thresholds.map((t) => `${Math.round(Number(t) * 100)}%`).join(', ') }} of it, once a month each. It only warns: nothing is stopped.</template>
          <template v-else>Set one to hear when this month's spend reaches a share of it. It only warns: nothing is stopped.</template>
          Who hears it and how: <RouterLink :to="{ name: 'account', params: { tab: 'notifications' } }" class="font-semibold text-primary hover:underline">Notifications</RouterLink>.
        </p>
      </div>
      <Button v-if="auth.can('billing.manage') && !editing" variant="outline" size="sm" class="bg-card shadow-none" @click="editing = true">{{ budget.amount ? 'Change' : 'Set a budget' }}</Button>
    </div>
    <div v-if="budget.amount && !editing" class="flex flex-col gap-2">
      <div class="flex flex-wrap items-baseline justify-between gap-2 text-sm">
        <span><span class="font-mono font-semibold">{{ formatMoney(budget.spend.amount, budget.spend.currency) }}</span> <span class="text-muted-foreground">of {{ formatMoney(budget.amount.amount, budget.amount.currency) }} this month, before tax</span></span>
        <span class="font-mono font-semibold" :class="used >= 100 ? 'text-destructive' : used >= 80 ? 'text-warning-foreground' : ''">{{ used }}%</span>
      </div>
      <div class="relative h-2.5 overflow-hidden rounded-full bg-muted" role="progressbar" :aria-valuenow="Math.min(used, 100)" aria-valuemin="0" aria-valuemax="100" aria-label="Share of the monthly budget used">
        <div class="h-full rounded-full" :class="used >= 100 ? 'bg-destructive' : used >= 80 ? 'bg-warning-foreground' : 'bg-primary'" :style="{ width: `${Math.min(used, 100)}%` }" />
      </div>
    </div>
    <form v-if="editing" class="flex flex-col gap-3" @submit.prevent="save(amount.trim())">
      <div class="flex flex-wrap items-end gap-3">
        <div class="flex min-w-0 flex-[1_1_200px] flex-col gap-1">
          <label for="budget-amount" class="text-sm font-semibold">Budget a month ({{ budget.spend.currency }}, before tax)</label>
          <Input id="budget-amount" v-model="amount" inputmode="decimal" placeholder="5000" class="h-10 font-mono" :aria-invalid="!!error" />
        </div>
        <div role="group" aria-label="Alert at" class="flex flex-wrap items-center gap-2">
          <span class="text-sm font-semibold">Alert at</span>
          <button v-for="p in SHARES" :key="p" type="button" :aria-pressed="shares.includes(p)" class="rounded-full border px-3 py-1.5 text-sm font-semibold"
            :class="shares.includes(p) ? 'border-primary bg-accent text-accent-foreground' : 'bg-card text-muted-foreground hover:bg-muted'" @click="toggle(p)">{{ p }}%</button>
        </div>
      </div>
      <p v-if="error" class="text-sm font-medium text-destructive">{{ error }}</p>
      <div class="flex flex-wrap gap-2">
        <Button type="submit" :disabled="busy || !amount.trim() || !shares.length">{{ busy ? 'Saving…' : 'Save budget' }}</Button>
        <Button v-if="budget.amount" type="button" variant="outline" class="bg-card shadow-none" :disabled="busy" @click="save(null)">Remove budget</Button>
        <Button type="button" variant="ghost" :disabled="busy" @click="editing = false">Cancel</Button>
      </div>
    </form>
  </section>
</template>
