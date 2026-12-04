<script setup lang="ts">
import type { PrimitiveProps } from "reka-ui"
import { computed, useAttrs, type HTMLAttributes } from "vue"
import type { ButtonVariants } from "."
import { cn } from "cn"
import { Primitive } from "reka-ui"
import { buttonVariants } from "."

interface Props extends PrimitiveProps {
  variant?: ButtonVariants["variant"]
  size?: ButtonVariants["size"]
  class?: HTMLAttributes["class"]
}

const props = withDefaults(defineProps<Props>(), {
  as: "button",
})
// An icon-only button shows what it does on hover: its accessible name, unless it has its own title.
const attrs = useAttrs()
const tooltip = computed(() => (attrs.title as string | undefined) ?? (String(props.size ?? "").startsWith("icon") ? (attrs["aria-label"] as string | undefined) : undefined))
</script>

<template>
  <Primitive
    data-slot="button"
    :data-variant="variant"
    :data-size="size"
    :as="as"
    :as-child="asChild"
    :title="tooltip"
    :class="cn(buttonVariants({ variant, size }), props.class)"
  >
    <slot />
  </Primitive>
</template>
