<script setup lang="ts">
import BrandMark from '@/components/brand/BrandMark.vue'
import { activeTheme } from '@/themes'
</script>

<template>
  <div class="flex min-h-svh flex-wrap gap-5 bg-background p-5">
    <section class="relative flex flex-[1_1_480px] flex-col gap-8 overflow-hidden rounded-[1.75rem] bg-sidebar p-10 text-hero-foreground md:p-12">
      <svg aria-hidden="true" viewBox="0 0 600 600" class="pointer-events-none absolute -right-44 -bottom-48 size-[600px] opacity-15">
        <circle v-for="r in [280, 210, 140, 70]" :key="r" cx="300" cy="300" :r="r" fill="none" stroke="var(--hero-accent)" stroke-width="2" />
      </svg>
      <BrandMark show-name inverse class="relative" />
      <div class="relative mt-8 max-w-md">
        <h2 class="text-4xl leading-tight font-bold text-white">{{ activeTheme.brand.tagline }}</h2>
        <p class="mt-4 text-base leading-relaxed text-hero-muted">{{ activeTheme.brand.pitch }}</p>
      </div>
      <p class="relative mt-auto text-sm text-hero-muted">GST-ready invoices · Indian data centres</p>
    </section>
    <main class="flex flex-[1_1_440px] items-center justify-center px-2 py-10">
      <div class="w-full max-w-md rounded-3xl border bg-card p-8 shadow-sm">
        <slot />
      </div>
    </main>
  </div>
</template>
