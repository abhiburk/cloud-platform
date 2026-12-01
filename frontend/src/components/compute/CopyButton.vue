<script setup lang="ts">
import { Copy } from 'lucide-vue-next'

/** A small copy button; the page does the copying (and the "Copied" toast). */
defineProps<{ text: string; label: string }>()
defineEmits<{ copy: [string] }>()
</script>

<template>
  <button type="button" class="inline-flex size-7 shrink-0 items-center justify-center rounded-lg border text-muted-foreground hover:bg-muted hover:text-foreground" :aria-label="label" @click="$emit('copy', text)"><Copy class="size-3.5" aria-hidden="true" /></button>
</template>
