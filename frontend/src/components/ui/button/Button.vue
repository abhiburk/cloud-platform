<script setup lang="ts">
import type { PrimitiveProps } from "reka-ui"
import { computed, useAttrs, type HTMLAttributes } from "vue"
import type { ButtonVariants } from "."
import { cn } from "cn"
import { Primitive } from "reka-ui"
import { buttonVariants } from "."
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from "@/components/ui/tooltip"

interface Props extends PrimitiveProps {
  variant?: ButtonVariants["variant"]
  size?: ButtonVariants["size"]
  class?: HTMLAttributes["class"]
}

defineOptions({ inheritAttrs: false })

const props = withDefaults(defineProps<Props>(), {
  as: "button",
})
// An icon-only button says what it does on hover and focus (its accessible name), unless it has a title of its own.
const attrs = useAttrs()
const tooltip = computed(() => attrs.title === undefined && String(props.size ?? "").startsWith("icon") ? (attrs["aria-label"] as string | undefined) : undefined)
</script>

<template>
  <TooltipProvider v-if="tooltip" :delay-duration="250">
    <Tooltip>
      <TooltipTrigger as-child>
        <Primitive v-bind="$attrs" data-slot="button" :data-variant="variant" :data-size="size" :as="as" :as-child="asChild" :class="cn(buttonVariants({ variant, size }), props.class)">
          <slot />
        </Primitive>
      </TooltipTrigger>
      <TooltipContent>{{ tooltip }}</TooltipContent>
    </Tooltip>
  </TooltipProvider>
  <Primitive v-else v-bind="$attrs" data-slot="button" :data-variant="variant" :data-size="size" :as="as" :as-child="asChild" :class="cn(buttonVariants({ variant, size }), props.class)">
    <slot />
  </Primitive>
</template>
