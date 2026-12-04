<script setup lang="ts">
import { LoaderCircle } from 'lucide-vue-next'
import { computed, onBeforeUnmount } from 'vue'
import { RouterLink } from 'vue-router'

import { Button } from '@/components/ui/button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { agoText } from '@/lib/dates'
import { useCloudTasks } from '@/lib/tasks'
import { useAuth } from '@/stores/auth'

/** The top bar's work in progress (like a cloud console's jobs): a spinner and count while anything runs; toasts when it ends. */
const auth = useAuth()
const { tasks, stop } = useCloudTasks(computed(() => auth.organization?.id))
onBeforeUnmount(stop)
</script>

<template>
  <DropdownMenu v-if="tasks.length">
    <DropdownMenuTrigger as-child>
      <Button variant="outline" class="h-9 gap-2 rounded-lg bg-card px-3 shadow-none" :aria-label="`${tasks.length} ${tasks.length === 1 ? 'task' : 'tasks'} in progress`">
        <LoaderCircle class="size-4 animate-spin text-primary motion-reduce:animate-none" aria-hidden="true" />
        <span class="text-[13px] font-semibold tabular-nums">{{ tasks.length }}</span>
        <span class="hidden text-[13px] text-muted-foreground sm:inline">{{ tasks.length === 1 ? 'task' : 'tasks' }}</span>
      </Button>
    </DropdownMenuTrigger>
    <DropdownMenuContent align="end" class="w-[min(360px,calc(100vw-24px))] p-0">
      <p class="border-b px-4 py-3 font-semibold">In progress</p>
      <div class="max-h-[360px] overflow-y-auto p-1">
        <DropdownMenuItem v-for="t in tasks" :key="t.key" as-child class="rounded-lg p-3">
          <RouterLink :to="t.href" class="flex items-start gap-3">
            <LoaderCircle class="mt-0.5 size-4 shrink-0 animate-spin text-primary motion-reduce:animate-none" aria-hidden="true" />
            <span class="min-w-0">
              <span class="block truncate text-sm font-medium">{{ t.label }}</span>
              <span class="block text-xs text-muted-foreground">Started {{ agoText(t.since) }}</span>
            </span>
          </RouterLink>
        </DropdownMenuItem>
      </div>
      <p class="border-t px-4 py-2.5 text-xs text-muted-foreground">You'll get a message here when each one finishes.</p>
    </DropdownMenuContent>
  </DropdownMenu>
</template>
