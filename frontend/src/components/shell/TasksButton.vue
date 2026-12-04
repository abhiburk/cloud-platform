<script setup lang="ts">
import { ListChecks, LoaderCircle } from 'lucide-vue-next'

import { Button } from '@/components/ui/button'
import { runningTasks, tasksDrawer } from '@/lib/tasks'

/** The header's way to the tasks drawer: a spinner and count while cloud work runs. */
</script>

<template>
  <Button variant="outline" size="icon" class="relative size-9 rounded-lg bg-card shadow-none"
    :aria-label="runningTasks.length ? `Tasks, ${runningTasks.length} in progress` : 'Tasks'" @click="tasksDrawer = true">
    <LoaderCircle v-if="runningTasks.length" class="size-4 animate-spin text-primary motion-reduce:animate-none" aria-hidden="true" />
    <ListChecks v-else class="size-4" aria-hidden="true" />
    <span v-if="runningTasks.length" class="absolute -top-1.5 -right-1.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-primary px-1 text-[10px] leading-none font-bold text-primary-foreground ring-2 ring-background" aria-hidden="true">{{ runningTasks.length > 9 ? '9+' : runningTasks.length }}</span>
  </Button>
</template>
