<script lang="ts" setup>
import type { ToasterProps } from "vue-sonner"
import { CircleCheckIcon, InfoIcon, Loader2Icon, OctagonXIcon, TriangleAlertIcon, XIcon } from "@lucide/vue"
import { cn } from "cn"
import { Toaster as Sonner } from "vue-sonner"

const props = defineProps<ToasterProps>()
// Dark toasts in the primary colour (bottom right); the kind shows in the icon's circle. Work in progress and its
// result share one toast (lib/tasks.ts).
const toastOptions = {
  classes: {
    toast: 'app-toast gap-3! px-4! py-3.5! shadow-[0_10px_28px_rgb(16_24_40/0.22)]! font-sans',
    title: 'text-sm! font-semibold!',
    description: 'text-[13px]! text-primary-foreground/75! mt-0.5',
    icon: 'size-7.5! m-0! shrink-0',
  },
}
</script>

<template>
  <Sonner
    :class="cn('toaster group', props.class)"
    :style="{
      '--normal-bg': 'var(--primary)',
      '--normal-text': 'var(--primary-foreground)',
      '--normal-border': 'color-mix(in oklab, var(--primary), black 25%)',
      '--border-radius': '14px',
    }"
    v-bind="props"
    :toast-options="props.toastOptions ?? toastOptions"
  >
    <template #success-icon>
      <span class="flex size-7.5 items-center justify-center rounded-full bg-success text-success-foreground"><CircleCheckIcon class="size-4" /></span>
    </template>
    <template #info-icon>
      <span class="flex size-7.5 items-center justify-center rounded-full bg-primary-foreground/15 text-primary-foreground"><InfoIcon class="size-4" /></span>
    </template>
    <template #warning-icon>
      <span class="flex size-7.5 items-center justify-center rounded-full bg-warning text-warning-foreground"><TriangleAlertIcon class="size-4" /></span>
    </template>
    <template #error-icon>
      <span class="flex size-7.5 items-center justify-center rounded-full bg-destructive text-white"><OctagonXIcon class="size-4" /></span>
    </template>
    <template #loading-icon>
      <span class="flex size-7.5 items-center justify-center rounded-full bg-primary-foreground/15"><Loader2Icon class="size-4 animate-spin motion-reduce:animate-none" /></span>
    </template>
    <template #close-icon>
      <XIcon class="size-4" />
    </template>
  </Sonner>
</template>
