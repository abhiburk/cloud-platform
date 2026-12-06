<script setup lang="ts">
import { Copy } from 'lucide-vue-next'
import { computed } from 'vue'

/**
 * A command to copy: the text scrolls in its own area and the copy button sits beside it (never over it), centred for
 * one line, at the top of a longer block.
 */
const props = defineProps<{ command: string; label: string }>()
defineEmits<{ copy: [string] }>()
const multiline = computed(() => props.command.includes('\n'))
</script>

<template>
  <div class="flex gap-1 rounded-xl bg-muted pr-1.5 pl-3" :class="multiline ? 'items-start' : 'items-center'">
    <pre class="min-w-0 flex-1 overflow-x-auto py-2.5 font-mono text-[13px]" :class="multiline ? 'max-h-72 overflow-y-auto' : ''">{{ command }}</pre>
    <button type="button" class="flex size-8 shrink-0 items-center justify-center rounded-lg text-muted-foreground hover:bg-background hover:text-foreground"
      :class="multiline ? 'mt-1.5' : ''" :aria-label="`Copy: ${label}`" title="Copy" @click="$emit('copy', command)"><Copy class="size-4" aria-hidden="true" /></button>
  </div>
</template>
