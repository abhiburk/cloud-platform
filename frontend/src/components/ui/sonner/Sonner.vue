<script lang="ts" setup>
import type { ToasterProps } from "vue-sonner"
import { CircleCheckIcon, InfoIcon, Loader2Icon, OctagonXIcon, TriangleAlertIcon, XIcon } from "@lucide/vue"
import { cn } from "cn"
import { Toaster as Sonner } from "vue-sonner"

const props = defineProps<ToasterProps>()
// Dark toasts in the primary colour with white icons. Work in progress and its
// result share one toast (lib/tasks.ts).
const toastOptions = {
  classes: {
    toast: 'app-toast gap-3! px-4! py-3.5! shadow-[0_10px_28px_rgb(16_24_40/0.22)]! font-sans',
    title: 'text-sm! font-semibold!',
    description: 'text-[13px]! text-primary-foreground/75! mt-0.5',
    icon: 'size-5! m-0! shrink-0 text-primary-foreground',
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
      <CircleCheckIcon class="size-5" />
    </template>
    <template #info-icon>
      <InfoIcon class="size-5" />
    </template>
    <template #warning-icon>
      <TriangleAlertIcon class="size-5" />
    </template>
    <template #error-icon>
      <OctagonXIcon class="size-5" />
    </template>
    <template #loading-icon>
      <Loader2Icon class="size-5 animate-spin motion-reduce:animate-none" />
    </template>
    <template #close-icon>
      <XIcon class="size-4" />
    </template>
  </Sonner>
</template>
