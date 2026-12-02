<script setup lang="ts">
import { AlertTriangle, OctagonX } from 'lucide-vue-next'
import { computed } from 'vue'
import { RouterLink } from 'vue-router'

import { accountNextText, accountStatusCause, useAccountStatus } from '@/lib/billing'
import { dateTimeText } from '@/lib/dates'

/**
 * On every page while CloudBill's enforcement touches the organization: a restriction ahead (amber), or restricted,
 * suspended or being closed (red), with why, what it means, what comes next and when, and where to settle it.
 */
const { status } = useAccountStatus()

const shown = computed(() => status.value && status.value.state !== 'active' ? status.value : null)
const cause = computed(() => accountStatusCause(shown.value?.reason ?? null))
const title = computed(() => {
  const why = cause.value.text
  switch (shown.value?.state) {
    case 'at_risk': return why.charAt(0).toUpperCase() + why.slice(1) + '.'
    case 'restricted': return `Your account is restricted: ${why}.`
    case 'suspended': return `Your account is suspended: ${why}.`
    default: return `Your account is being closed: ${why}.`
  }
})
const meaning = computed(() => {
  switch (shown.value?.state) {
    case 'at_risk': return ''
    case 'restricted': return 'Nothing new can be created or started; what runs keeps running. It is lifted on its own once settled.'
    case 'suspended': return 'Your machines are stopped; disks, addresses and data are kept. They start again on their own once settled.'
    default: return 'Your machines are stopped. Pay what is due now: staff will contact you before anything is deleted.'
  }
})
const next = computed(() => shown.value?.next ? `${accountNextText[shown.value.next.action]} on ${dateTimeText(shown.value.next.at)} unless it is settled.` : '')
</script>

<template>
  <div
    v-if="shown"
    role="status"
    class="flex flex-wrap items-start gap-x-3 gap-y-2 rounded-2xl border px-4 py-3 text-sm"
    :class="shown.state === 'at_risk' ? 'border-warning-foreground/25 bg-warning text-warning-foreground' : 'border-destructive/40 bg-destructive/10 text-destructive'"
  >
    <component :is="shown.state === 'at_risk' ? AlertTriangle : OctagonX" class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
    <p class="min-w-0 flex-1 basis-64">
      <span class="font-semibold">{{ title }}</span>{{ meaning ? ` ${meaning}` : '' }}<span v-if="next" class="font-medium">{{ ` ${next}` }}</span>
    </p>
    <RouterLink :to="cause.to" class="shrink-0 font-semibold underline">{{ cause.action }}</RouterLink>
  </div>
</template>
