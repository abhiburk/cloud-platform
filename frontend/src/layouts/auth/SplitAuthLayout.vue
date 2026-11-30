<script setup lang="ts">
import BrandMark from '@/components/brand/BrandMark.vue'
import { activeTheme } from '@/themes'
</script>

<template>
  <!-- Phones and tablets: a compact brand band on top with the form card overlapping its lower edge.
       Laptops and up (lg): the brand panel on the left at a fixed height; only the form side scrolls if needed. -->
  <div class="flex min-h-svh flex-col bg-background lg:h-svh lg:flex-row lg:gap-5 lg:p-5">
    <section
      class="relative flex shrink-0 flex-col gap-4 overflow-hidden bg-sidebar px-6 pt-8 pb-24 text-hero-foreground sm:px-10
             lg:h-full lg:w-[46%] lg:gap-8 lg:rounded-[1.75rem] lg:p-12"
    >
      <svg aria-hidden="true" viewBox="0 0 600 600" class="pointer-events-none absolute -right-56 -bottom-72 size-[600px] opacity-15 lg:-right-44 lg:-bottom-48">
        <circle v-for="r in [280, 210, 140, 70]" :key="r" cx="300" cy="300" :r="r" fill="none" stroke="var(--hero-accent)" stroke-width="2" />
      </svg>
      <BrandMark show-name inverse class="relative" />
      <div class="relative max-w-md lg:mt-8">
        <h2 class="text-2xl leading-tight font-bold text-white sm:text-3xl lg:text-4xl">{{ activeTheme.brand.tagline }}</h2>
        <p class="mt-4 hidden text-base leading-relaxed text-hero-muted lg:block">{{ activeTheme.brand.pitch }}</p>
      </div>
      <p class="relative mt-auto hidden text-sm text-hero-muted lg:block">GST-ready invoices · Indian data centres</p>
    </section>
    <main class="relative z-10 -mt-16 flex min-w-0 flex-1 items-start justify-center px-4 pb-8 lg:mt-0 lg:items-stretch lg:overflow-y-auto lg:px-2 lg:py-1">
      <div class="w-full max-w-md rounded-3xl border bg-card p-6 shadow-sm lg:my-auto">
        <slot />
      </div>
    </main>
  </div>
</template>
