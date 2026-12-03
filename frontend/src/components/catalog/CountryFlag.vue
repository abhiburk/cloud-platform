<script setup lang="ts">
import { computed } from 'vue'

/** A region's flag from its ISO country code (flag-icons, MIT): every flag's URL is bundled, the browser fetches only the one shown. */
const flags = import.meta.glob<string>('/node_modules/flag-icons/flags/4x3/*.svg', { eager: true, query: '?no-inline', import: 'default' })
/** `icon`: the region's own icon (set by the tenant), shown instead of the flag. */
const props = withDefaults(defineProps<{ code: string | null | undefined; icon?: string | null; size?: 'sm' | 'md' | 'lg' }>(), { size: 'md', icon: null })
const src = computed(() => (props.code ? flags[`/node_modules/flag-icons/flags/4x3/${props.code.toLowerCase()}.svg`] : undefined))
const name = computed(() => (props.code ? new Intl.DisplayNames(undefined, { type: 'region' }).of(props.code.toUpperCase()) : undefined))
const box = { sm: 'h-3 w-4', md: 'h-4 w-[22px]', lg: 'h-5 w-[30px]' }
</script>

<template>
  <img v-if="icon" :src="icon" alt="" class="shrink-0 rounded-[3px] object-contain" :class="box[size]" />
  <img v-else-if="src" :src="src" :alt="name" :title="name" class="shrink-0 rounded-[3px] object-cover ring-1 ring-black/10" :class="box[size]" />
</template>
