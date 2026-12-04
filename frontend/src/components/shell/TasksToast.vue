<script setup lang="ts">
import { PanelRightOpen } from 'lucide-vue-next'

import { runningTasks, tasksDrawer } from '@/lib/tasks'

/** The work-in-progress toast's title: the newest task; a click opens every task in the drawer (TaskIndicator). */
</script>

<template>
  <button v-if="runningTasks.length" type="button" class="flex w-full items-center gap-2 text-left"
    :aria-label="`${runningTasks.length} ${runningTasks.length === 1 ? 'task' : 'tasks'} in progress. Show them.`" @click="tasksDrawer = true">
    <span class="min-w-0 flex-1 truncate">{{ runningTasks[0]!.label }}</span>
    <span v-if="runningTasks.length > 1" class="shrink-0 rounded-full bg-primary-foreground/15 px-2 py-0.5 text-[12px] font-semibold tabular-nums">+{{ runningTasks.length - 1 }}</span>
    <span class="flex size-7 shrink-0 items-center justify-center rounded-full bg-primary-foreground/15 hover:bg-primary-foreground/25"><PanelRightOpen class="size-4" aria-hidden="true" /></span>
  </button>
</template>
