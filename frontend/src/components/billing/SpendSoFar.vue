<script setup lang="ts">
import { computed } from 'vue'

import { partText, useSpend } from '@/lib/billing'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/**
 * What one resource has cost since the last invoice, before tax (CloudBill's estimate; a machine includes its public
 * IPv4 and licence). Only for members with billing access; nothing shown until CloudBill has rated something.
 */
const props = defineProps<{ kind: 'machine' | 'volume' | 'network'; id: string; compact?: boolean }>()
const auth = useAuth()
const { data: spend } = useSpend(computed(() => auth.organization?.id), computed(() => auth.can('billing.view')))
const mine = computed(() => spend.value?.resources.find((r) => r.kind === props.kind && r.id === props.id))
</script>

<template>
  <span v-if="compact && mine" class="text-[12px] text-muted-foreground"><span class="font-mono text-foreground">{{ formatMoney(mine.amount.amount, mine.amount.currency) }}</span> so far</span>
  <div v-else-if="!compact && spend && auth.can('billing.view')" class="rounded-2xl bg-muted p-3 text-[13px]">
    <p class="text-muted-foreground">Since your last invoice</p>
    <p class="font-mono text-lg font-bold">{{ mine ? formatMoney(mine.amount.amount, mine.amount.currency) : formatMoney('0.00', spend.currency) }}</p>
    <ul v-if="mine && mine.parts.length > 1" class="mt-1 flex flex-col gap-0.5 text-muted-foreground">
      <li v-for="p in mine.parts" :key="p.part" class="flex"><span>{{ partText[p.part] ?? p.part }}</span><span class="ml-auto font-mono">{{ formatMoney(p.amount, mine.amount.currency) }}</span></li>
    </ul>
    <p class="mt-1 text-[12px] text-muted-foreground">Before tax · updated hourly</p>
  </div>
</template>
