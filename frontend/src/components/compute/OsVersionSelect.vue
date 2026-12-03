<script setup lang="ts">
import { ChevronsUpDown } from 'lucide-vue-next'
import { computed } from 'vue'

import { Select, SelectContent, SelectItem, SelectTrigger } from '@/components/ui/select'

/**
 * An OS's versions on its card (Create machine): a soft field showing the chosen version, opening a list with the
 * newest marked. One version only: shown as text, nothing to open.
 */
const props = defineProps<{ os: string; versions: { name: string; os_version: string | null }[]; modelValue: string; active: boolean }>()
const emit = defineEmits<{ 'update:modelValue': [name: string] }>()
const label = (v: { name: string; os_version: string | null }) => v.os_version ?? v.name
const current = computed(() => props.versions.find((v) => v.name === props.modelValue) ?? props.versions[0]!)
</script>

<template>
  <div v-if="versions.length === 1" class="flex h-9 items-center justify-between rounded-xl bg-muted/60 px-3 text-[13px]">
    <span class="text-muted-foreground">Version</span><span class="font-medium">{{ label(current) }}</span>
  </div>
  <!-- Opening the list doesn't select the card a second time; picking a version selects both. -->
  <div v-else @click.stop @keydown.stop>
    <Select :model-value="current.name" @update:model-value="emit('update:modelValue', String($event))">
      <SelectTrigger
        :aria-label="`${os} version`"
        class="h-9 w-full rounded-xl border-0 px-3 text-[13px] shadow-none [&>svg:last-child]:hidden"
        :class="active ? 'bg-card ring-1 ring-primary/30' : 'bg-muted/60 hover:bg-muted'"
      >
        <span class="text-muted-foreground">Version</span>
        <span class="ml-auto flex items-center gap-1.5 font-medium">{{ label(current) }}<ChevronsUpDown class="size-3.5 text-muted-foreground" aria-hidden="true" /></span>
      </SelectTrigger>
      <SelectContent class="min-w-[var(--reka-select-trigger-width)] rounded-xl">
        <SelectItem v-for="(v, i) in versions" :key="v.name" :value="v.name" class="rounded-lg py-2">
          <span class="flex w-full items-center gap-2">
            <span class="font-medium">{{ label(v) }}</span>
            <span v-if="i === 0" class="rounded-full bg-secondary px-1.5 py-0.5 text-[11px] font-semibold text-secondary-foreground">Latest</span>
          </span>
        </SelectItem>
      </SelectContent>
    </Select>
  </div>
</template>
