<script setup lang="ts">
/** An operating system image's icon: the one staff uploaded, else its first letters on a tile (Windows blue, others the theme's). */
const props = withDefaults(defineProps<{ image: { name: string; os_family: string; icon_url?: string | null }; size?: 'sm' | 'md' | 'lg' }>(), { size: 'md' })
const box = { sm: 'size-5 rounded-md text-[9px]', md: 'size-9 rounded-xl text-[13px]', lg: 'size-16 rounded-2xl text-xl' }
const tone = props.image.os_family === 'windows' ? 'bg-blue-500/15 text-blue-700 dark:text-blue-300' : 'bg-secondary text-primary'
</script>

<template>
  <img v-if="image.icon_url" :src="image.icon_url" :alt="image.name" class="shrink-0 object-contain" :class="box[size]" />
  <span v-else class="flex shrink-0 items-center justify-center font-mono font-bold" :class="[box[size], tone]" :title="image.name" aria-hidden="true">{{ image.name.slice(0, 2) }}</span>
</template>
