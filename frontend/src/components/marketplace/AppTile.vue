<script setup lang="ts">
import { computed } from 'vue'

/** An app's logo, or its initials on a soft colour chosen from its name (the same every time). */
const props = withDefaults(defineProps<{ name: string; logo: string | null; size?: 'sm' | 'md' | 'lg' }>(), { size: 'md' })
const tones = ['bg-orange-100 text-orange-800', 'bg-blue-100 text-blue-800', 'bg-indigo-100 text-indigo-800', 'bg-green-100 text-green-800', 'bg-sky-100 text-sky-800',
  'bg-amber-100 text-amber-800', 'bg-teal-100 text-teal-800', 'bg-purple-100 text-purple-800']
const tone = computed(() => tones[[...props.name].reduce((h, c) => (h * 31 + c.charCodeAt(0)) >>> 0, 7) % tones.length])
// First letter of the first word, then its next capital (cPanel → cP, WordPress → WP) or its second letter (Docker → Do).
const initials = computed(() => {
  const w = props.name.trim().split(/\s+/)[0] ?? ''
  const capital = w.slice(1).match(/[A-Z0-9]/)?.[0]
  return w[0] ? w[0] + (capital ?? w[1] ?? '') : '?'
})
const box = computed(() => ({ sm: 'size-9 rounded-[10px] text-[13px]', md: 'size-11 rounded-xl text-[15px]', lg: 'size-16 rounded-2xl text-xl' })[props.size])
</script>

<template>
  <img v-if="logo" :src="logo" alt="" class="shrink-0 object-cover" :class="box" />
  <span v-else class="flex shrink-0 items-center justify-center font-mono font-semibold" :class="[box, tone]" aria-hidden="true">{{ initials }}</span>
</template>
