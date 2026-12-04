<script setup lang="ts">
import { ChevronUp } from 'lucide-vue-next'

import { runningTasks, showTasksToast, tasksOpen } from '@/lib/tasks'

/** The work-in-progress toast's title: the newest task, and a chevron that opens every running one (TasksToastList). */
</script>

<template>
  <div v-if="runningTasks.length" class="flex w-full flex-col">
    <button type="button" class="flex w-full items-center gap-2 text-left" :aria-expanded="tasksOpen"
      :aria-label="`${runningTasks.length} ${runningTasks.length === 1 ? 'task' : 'tasks'} in progress. ${tasksOpen ? 'Hide' : 'Show'} them.`" @click="tasksOpen = !tasksOpen; showTasksToast()">
      <span class="min-w-0 flex-1 truncate">{{ runningTasks[0]!.label }}</span>
      <span v-if="runningTasks.length > 1" class="shrink-0 rounded-full bg-primary-foreground/15 px-2 py-0.5 text-[12px] font-semibold tabular-nums">+{{ runningTasks.length - 1 }}</span>
      <span class="flex size-6 shrink-0 items-center justify-center rounded-full bg-primary-foreground/15">
        <ChevronUp class="size-4 transition-transform" :class="tasksOpen ? 'rotate-180' : ''" aria-hidden="true" /></span>
    </button>
  </div>
</template>
