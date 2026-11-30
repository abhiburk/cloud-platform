<script setup lang="ts">
import { Eye, EyeOff } from 'lucide-vue-next'
import { ref } from 'vue'

import { Input } from '@/components/ui/input'
import { cn } from '@/lib/utils'

/** A password field with a show/hide eye. The toggle is a real button, announced as pressed when the password shows. */
const props = defineProps<{ id: string; autocomplete: string; invalid?: boolean; class?: string }>()
const value = defineModel<string>({ required: true })
const visible = ref(false)
</script>

<template>
  <div class="relative">
    <Input
      :id="props.id"
      v-model="value"
      :type="visible ? 'text' : 'password'"
      :autocomplete="props.autocomplete"
      :aria-invalid="props.invalid || undefined"
      spellcheck="false"
      autocapitalize="off"
      :class="cn('pr-11', props.class)"
    />
    <button
      type="button"
      class="absolute inset-y-0 right-0 flex w-11 items-center justify-center rounded-r-lg text-muted-foreground hover:text-foreground focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none"
      :aria-label="visible ? 'Hide password' : 'Show password'"
      :aria-pressed="visible"
      :aria-controls="props.id"
      @click="visible = !visible"
    >
      <EyeOff v-if="visible" class="size-[18px]" aria-hidden="true" />
      <Eye v-else class="size-[18px]" aria-hidden="true" />
    </button>
  </div>
</template>
