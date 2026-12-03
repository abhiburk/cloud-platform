<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink } from 'vue-router'

import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { useBalance } from '@/lib/billing'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/**
 * Before buying a service: what it costs, what is charged when, what it replaces, and whether the wallet covers it.
 * Stays open on a refusal (shown here) so nothing is lost; the parent closes it on success.
 */
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{
  title: string
  description?: string
  /** Label → value lines of the price breakdown. */
  rows: { label: string; value: string; strong?: boolean }[]
  /** What a prepaid wallet must cover (before tax), or null when nothing is charged up front. */
  due: { amount: string; currency: string } | null
  notes?: string[]
  confirm: string
  busy: boolean
  error: string
}>()
const emit = defineEmits<{ confirm: [] }>()
const auth = useAuth()
const { data: balance } = useBalance(computed(() => auth.organization?.id), computed(() => open.value && auth.can('billing.view')))
const available = computed(() => (balance.value?.payment_model === 'prepaid' ? balance.value.wallet?.available ?? null : null))
// Shown, not enforced: CloudBill decides (tax is added when charged).
const short = computed(() => !!props.due && !!available.value && Number(available.value.amount) < Number(props.due.amount))
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent class="sm:max-w-md">
      <DialogHeader>
        <DialogTitle>{{ title }}</DialogTitle>
        <DialogDescription v-if="description">{{ description }}</DialogDescription>
      </DialogHeader>
      <form class="flex min-w-0 flex-col gap-4" @submit.prevent="emit('confirm')">
        <slot />
        <dl class="flex flex-col gap-2 rounded-2xl bg-muted/60 p-4 text-sm">
          <div v-for="r in rows" :key="r.label" class="flex justify-between gap-4">
            <dt class="text-muted-foreground">{{ r.label }}</dt>
            <dd class="text-right" :class="r.strong ? 'font-mono font-semibold' : ''">{{ r.value }}</dd>
          </div>
          <div v-if="available" class="mt-1 flex justify-between gap-4 border-t pt-2">
            <dt class="text-muted-foreground">Your wallet</dt>
            <dd class="font-mono">{{ formatMoney(available.amount, available.currency) }}</dd>
          </div>
        </dl>
        <ul v-if="notes?.length" class="flex flex-col gap-1 text-[13px] text-muted-foreground">
          <li v-for="n in notes" :key="n">{{ n }}</li>
        </ul>
        <p v-if="short && !error" class="rounded-xl bg-warning p-3 text-[13px] text-warning-foreground">
          Your wallet doesn't cover this yet. <RouterLink :to="{ name: 'add-funds' }" class="font-semibold underline">Add funds</RouterLink> first.
        </p>
        <p v-if="error" class="rounded-xl bg-destructive/10 p-3 text-[13px] text-destructive" role="alert">
          {{ error }} <RouterLink v-if="/wallet|funds/i.test(error)" :to="{ name: 'add-funds' }" class="font-semibold underline">Add funds</RouterLink>
        </p>
        <DialogFooter>
          <Button type="button" variant="outline" @click="open = false">Cancel</Button>
          <Button type="submit" :disabled="busy || short">{{ busy ? 'Working…' : confirm }}</Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
</template>
