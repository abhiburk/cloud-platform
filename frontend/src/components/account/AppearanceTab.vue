<script setup lang="ts">
import { Monitor, Moon, Sun } from 'lucide-vue-next'

import SectionHeader from '@/components/layout/SectionHeader.vue'
import { colorMode } from '@/lib/theme'

/** Light, dark or the device's choice; saved in this browser. */
const modes = [['light', 'Light', Sun], ['dark', 'Dark', Moon], ['auto', 'Same as my device', Monitor]] as const
</script>

<template>
  <section class="flex flex-col gap-5 rounded-[22px] border bg-card p-6">
    <SectionHeader title="Appearance" hint="Saved in this browser." />
    <div role="radiogroup" aria-label="Theme" class="grid gap-3 sm:grid-cols-3">
      <button v-for="m in modes" :key="m[0]" type="button" role="radio" :aria-checked="colorMode === m[0]" class="flex items-center gap-3 rounded-2xl border p-4 text-left text-sm font-semibold"
        :class="colorMode === m[0] ? 'border-primary bg-accent ring-1 ring-primary' : 'bg-card hover:bg-muted'" @click="colorMode = m[0]">
        <component :is="m[2]" class="size-5 text-primary" aria-hidden="true" />{{ m[1] }}
      </button>
    </div>
  </section>
</template>
