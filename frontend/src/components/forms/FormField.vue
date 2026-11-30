<script setup lang="ts">
import { Label } from '@/components/ui/label'

/** A labelled form field with its hint and the server's error message (design: errors sit on their field). */
defineProps<{ id: string; label: string; error?: string; hint?: string; optional?: boolean }>()
</script>

<template>
  <div class="flex flex-col gap-1.5">
    <div class="flex items-center gap-2">
      <Label :for="id" class="text-sm font-semibold">
        {{ label }}<span v-if="optional" class="font-normal text-muted-foreground"> (optional)</span>
      </Label>
      <slot name="aside" />
    </div>
    <slot />
    <p v-if="error" :id="`${id}-error`" class="text-sm font-medium text-destructive">{{ error }}</p>
    <p v-else-if="hint" :id="`${id}-hint`" class="text-xs text-muted-foreground">{{ hint }}</p>
  </div>
</template>
