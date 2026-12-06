<script setup lang="ts">
import { Info } from 'lucide-vue-next'

import { Label } from '@/components/ui/label'
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip'

/**
 * A labelled form field with its hint and the server's error message (design: errors sit on their field). `tooltip`:
 * what the field means, behind an info icon beside the label.
 */
defineProps<{ id: string; label: string; error?: string; hint?: string; optional?: boolean; tooltip?: string }>()
</script>

<template>
  <div class="flex flex-col gap-1.5">
    <div class="flex items-center gap-2">
      <Label :for="id" class="text-sm font-semibold">
        {{ label }}<span v-if="optional" class="font-normal text-muted-foreground"> (optional)</span>
      </Label>
      <Tooltip v-if="tooltip">
        <TooltipTrigger as-child>
          <button type="button" class="text-muted-foreground hover:text-foreground" :aria-label="`About ${label}`"><Info class="size-3.5" aria-hidden="true" /></button>
        </TooltipTrigger>
        <TooltipContent class="max-w-72">{{ tooltip }}</TooltipContent>
      </Tooltip>
      <slot name="aside" />
    </div>
    <slot />
    <p v-if="error" :id="`${id}-error`" class="text-sm font-medium text-destructive">{{ error }}</p>
    <p v-else-if="hint" :id="`${id}-hint`" class="text-xs text-muted-foreground">{{ hint }}</p>
  </div>
</template>
