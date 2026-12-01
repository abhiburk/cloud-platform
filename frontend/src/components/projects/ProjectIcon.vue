<script setup lang="ts">
import { Briefcase, Code, Database, FlaskConical, Folder, Globe, GraduationCap, Heart, Rocket, Server, Shield, ShoppingCart } from 'lucide-vue-next'
import { computed } from 'vue'

/** A project's icon: an uploaded image, or a chosen icon on its colour. */
const props = defineProps<{ icon: string; color: string; image?: string | null; size?: 'sm' | 'md' | 'lg' }>()
const icons = { folder: Folder, rocket: Rocket, globe: Globe, server: Server, database: Database, 'shopping-cart': ShoppingCart, 'flask-conical': FlaskConical,
  shield: Shield, code: Code, briefcase: Briefcase, 'graduation-cap': GraduationCap, heart: Heart } as Record<string, unknown>
// Project colours are the customer's choice (data, not theme): light and dark pairs.
const colors: Record<string, string> = {
  teal: 'bg-teal-100 text-teal-700 dark:bg-teal-900/60 dark:text-teal-200', blue: 'bg-blue-100 text-blue-700 dark:bg-blue-900/60 dark:text-blue-200',
  violet: 'bg-violet-100 text-violet-700 dark:bg-violet-900/60 dark:text-violet-200', rose: 'bg-rose-100 text-rose-700 dark:bg-rose-900/60 dark:text-rose-200',
  amber: 'bg-amber-100 text-amber-800 dark:bg-amber-900/60 dark:text-amber-200', lime: 'bg-lime-100 text-lime-800 dark:bg-lime-900/60 dark:text-lime-200',
  slate: 'bg-slate-200 text-slate-700 dark:bg-slate-800 dark:text-slate-200',
}
const box = computed(() => ({ sm: 'size-6 rounded-md', md: 'size-9 rounded-lg', lg: 'size-14 rounded-2xl' })[props.size ?? 'md'])
const glyph = computed(() => ({ sm: 'size-3.5', md: 'size-4.5', lg: 'size-7' })[props.size ?? 'md'])
</script>

<template>
  <img v-if="image" :src="image" alt="" :class="['shrink-0 object-cover', box]" />
  <span v-else :class="['flex shrink-0 items-center justify-center', box, colors[color] ?? colors.teal]">
    <component :is="icons[icon] ?? Folder" :class="glyph" aria-hidden="true" />
  </span>
</template>
