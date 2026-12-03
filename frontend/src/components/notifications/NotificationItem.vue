<script setup lang="ts">
import { AlertTriangle, Bell, CheckCircle2, CreditCard, LifeBuoy, Server, ShieldCheck, Users } from 'lucide-vue-next'
import { computed } from 'vue'

import { agoText } from '@/lib/dates'
import type { PortalNotification } from '@/lib/notifications'

/** One notification: what it is about (icon), the words, how long ago, and whether it is unread. */
const props = defineProps<{ notification: PortalNotification; compact?: boolean }>()
const icon = computed(() => ({ security: ShieldCheck, resources: Server, billing: CreditCard, team: Users, support: LifeBuoy, product: Bell })[props.notification.category ?? 'product'] ?? Bell)
const tone = computed(() => ({
  danger: 'bg-destructive/10 text-destructive', warning: 'bg-warning text-warning-foreground', success: 'bg-success text-success-foreground', info: 'bg-secondary text-primary',
})[props.notification.level])
</script>

<template>
  <div class="flex w-full items-start gap-3 text-left">
    <span class="relative flex size-9 shrink-0 items-center justify-center rounded-xl" :class="tone">
      <component :is="notification.level === 'danger' ? AlertTriangle : notification.level === 'success' ? CheckCircle2 : icon" class="size-4" aria-hidden="true" />
    </span>
    <span class="min-w-0 flex-1">
      <span class="flex items-baseline gap-2">
        <span class="min-w-0 flex-1 text-sm" :class="notification.read_at ? 'font-medium' : 'font-semibold'">{{ notification.title }}</span>
        <span class="shrink-0 text-[12px] text-muted-foreground">{{ agoText(notification.created_at) }}</span>
      </span>
      <span class="mt-0.5 block text-[13px] text-muted-foreground" :class="compact ? 'line-clamp-2' : ''">{{ notification.body }}</span>
    </span>
    <span v-if="!notification.read_at" class="mt-1.5 size-2 shrink-0 rounded-full bg-primary" aria-label="Unread" />
  </div>
</template>
