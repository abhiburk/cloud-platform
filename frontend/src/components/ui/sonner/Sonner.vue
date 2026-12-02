<script lang="ts" setup>
import type { ToasterProps } from "vue-sonner"
import { CircleCheckIcon, InfoIcon, Loader2Icon, OctagonXIcon, TriangleAlertIcon, XIcon } from "@lucide/vue"
import { cn } from "cn"
import { Toaster as Sonner } from "vue-sonner"

const props = defineProps<ToasterProps>()
// Design "A": a white card with a soft shadow; the kind shows in the icon, in a tinted circle of its colour (theme tokens).
const toastOptions = {
  classes: {
    toast: 'items-start! gap-3! px-4! py-3.5! shadow-[0_6px_20px_rgb(16_24_40/0.08)]! font-sans',
    title: 'text-sm! font-semibold!',
    description: 'text-[13px]! text-muted-foreground! mt-0.5',
    icon: 'size-7.5! m-0! shrink-0',
  },
}
</script>

<template>
  <Sonner
    :class="cn('toaster group', props.class)"
    :style="{
      '--normal-bg': 'var(--card)',
      '--normal-text': 'var(--card-foreground)',
      '--normal-border': 'var(--border)',
      '--border-radius': '14px',
    }"
    v-bind="props"
    :toast-options="props.toastOptions ?? toastOptions"
  >
    <template #success-icon>
      <span class="flex size-7.5 items-center justify-center rounded-full bg-success text-success-foreground"><CircleCheckIcon class="size-4" /></span>
    </template>
    <template #info-icon>
      <span class="flex size-7.5 items-center justify-center rounded-full bg-info text-info-foreground"><InfoIcon class="size-4" /></span>
    </template>
    <template #warning-icon>
      <span class="flex size-7.5 items-center justify-center rounded-full bg-warning text-warning-foreground"><TriangleAlertIcon class="size-4" /></span>
    </template>
    <template #error-icon>
      <span class="flex size-7.5 items-center justify-center rounded-full bg-destructive/10 text-destructive"><OctagonXIcon class="size-4" /></span>
    </template>
    <template #loading-icon>
      <div>
        <Loader2Icon class="size-4 animate-spin" />
      </div>
    </template>
    <template #close-icon>
      <XIcon class="size-4" />
    </template>
  </Sonner>
</template>
