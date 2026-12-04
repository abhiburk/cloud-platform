<script setup lang="ts">
import { RouterLink } from 'vue-router'

import { agoText } from '@/lib/dates'
import { runningTasks } from '@/lib/tasks'

/** Every running task, each a link to its page (the work-in-progress toast, opened). */
</script>

<template>
  <ul class="mt-1 flex max-h-60 flex-col gap-0.5 overflow-y-auto border-t border-primary-foreground/15 pt-2 font-normal">
    <li v-for="t in runningTasks" :key="t.key">
      <RouterLink :to="t.href" class="block rounded-lg px-2 py-1.5 hover:bg-primary-foreground/10">
        <span class="block truncate text-[13px] font-medium">{{ t.label }}</span>
        <span class="block text-xs opacity-70">Started {{ agoText(t.since) }}</span>
      </RouterLink>
    </li>
  </ul>
</template>
