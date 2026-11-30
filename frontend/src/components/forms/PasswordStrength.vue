<script setup lang="ts">
import { computed } from 'vue'

/**
 * A guide while choosing a password: Too short / Fair / Good / Strong, in red → orange → yellow → green, always with
 * the word (colour alone is not enough). The rule sits on the same line, and that line always keeps its height, so
 * the form never jumps when the label appears. The server decides: 12+ characters and not found in known leaks.
 */
const props = defineProps<{ password: string; id?: string }>()

const level = computed(() => {
  const p = props.password
  if (p === '') return 0
  if (p.length < 12) return 1
  const kinds = [/[a-z]/, /[A-Z]/, /\d/, /[^A-Za-z0-9]/].filter((r) => r.test(p)).length
  if (p.length >= 20 || (p.length >= 16 && kinds >= 3)) return 4
  if (p.length >= 16 || kinds >= 3) return 3
  return 2
})
const steps = [
  { label: '', bar: '', text: '' },
  { label: 'Too short', bar: 'bg-meter-1', text: 'text-meter-1' },
  { label: 'Fair', bar: 'bg-meter-2', text: 'text-meter-2' },
  { label: 'Good', bar: 'bg-meter-3', text: 'text-meter-3' },
  { label: 'Strong', bar: 'bg-meter-4', text: 'text-meter-4' },
]
const current = computed(() => steps[level.value]!)
</script>

<template>
  <div class="flex flex-col gap-1.5">
    <div class="flex gap-1" aria-hidden="true">
      <span v-for="i in 4" :key="i" class="h-1.5 flex-1 rounded-full transition-colors" :class="i <= level ? current.bar : 'bg-border'" />
    </div>
    <div class="flex h-4 items-center justify-between gap-3 text-xs leading-4">
      <span :id="id" class="text-muted-foreground">12+ characters, not a leaked password</span>
      <span class="font-semibold" :class="current.text" aria-live="polite">{{ current.label }}</span>
    </div>
  </div>
</template>
