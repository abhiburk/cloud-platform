<script setup lang="ts">
import type { SelectContentEmits, SelectContentProps } from "reka-ui"
import type { HTMLAttributes, VNode } from "vue"
import { Comment, Fragment, useSlots } from "vue"
import { reactiveOmit } from "@vueuse/core"
import { cn } from "cn"
import {
  SelectContent,
  SelectPortal,
  SelectViewport,
  useForwardPropsEmits,
} from "reka-ui"
import { SelectScrollDownButton, SelectScrollUpButton } from "."

defineOptions({
  inheritAttrs: false,
})

const props = withDefaults(
  defineProps<SelectContentProps & { class?: HTMLAttributes["class"]; empty?: string }>(),
  {
    position: "popper",
    empty: "Nothing to choose yet",
  },
)

// No options (an empty list, e.g. no SSH keys yet): say so instead of an empty box. Callers can word it (`empty`).
const slots = useSlots()
const real = (nodes: VNode[]): boolean => nodes.some((n) => n.type === Fragment ? real((n.children as VNode[] | null) ?? []) : n.type !== Comment)
const hasOptions = () => real(slots.default?.() ?? [])
const emits = defineEmits<SelectContentEmits>()

const delegatedProps = reactiveOmit(props, "class", "empty")

const forwarded = useForwardPropsEmits(delegatedProps, emits)
</script>

<template>
  <SelectPortal>
    <SelectContent
      data-slot="select-content"
      v-bind="{ ...$attrs, ...forwarded }"
      :class="cn(
        'bg-popover text-popover-foreground data-[state=open]:animate-in data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:fade-in-0 data-[state=closed]:zoom-out-95 data-[state=open]:zoom-in-95 data-[side=bottom]:slide-in-from-top-2 data-[side=left]:slide-in-from-right-2 data-[side=right]:slide-in-from-left-2 data-[side=top]:slide-in-from-bottom-2 relative z-50 max-h-(--reka-select-content-available-height) min-w-[8rem] overflow-x-hidden overflow-y-auto rounded-md border shadow-md',
        position === 'popper'
          && 'data-[side=bottom]:translate-y-1 data-[side=left]:-translate-x-1 data-[side=right]:translate-x-1 data-[side=top]:-translate-y-1',
        props.class,
      )
      "
    >
      <SelectScrollUpButton />
      <SelectViewport :class="cn('p-1', position === 'popper' && 'h-(--reka-select-trigger-height) w-full min-w-(--reka-select-trigger-width) scroll-my-1')">
        <slot v-if="hasOptions()" />
        <p v-else data-slot="select-empty" class="px-2 py-3 text-center text-sm text-muted-foreground">{{ empty }}</p>
      </SelectViewport>
      <SelectScrollDownButton />
    </SelectContent>
  </SelectPortal>
</template>
