<script setup lang="ts">
import { LoaderCircle } from 'lucide-vue-next'
import { computed, onBeforeUnmount } from 'vue'
import { RouterLink } from 'vue-router'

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
  <!-- A floating pill at the bottom centre while work runs (easy to notice, clear of the header and the toasts). -->
  <Transition enter-from-class="translate-y-4 opacity-0" leave-to-class="translate-y-4 opacity-0" enter-active-class="transition duration-200" leave-active-class="transition duration-200">
    <div v-if="tasks.length" class="fixed bottom-5 left-1/2 z-50 -translate-x-1/2">
      <DropdownMenu>
        <DropdownMenuTrigger as-child>
          <button type="button" class="flex max-w-[min(92vw,460px)] items-center gap-2.5 rounded-full border bg-foreground px-4 py-2.5 text-background shadow-lg hover:opacity-95"
            :aria-label="`${tasks.length} ${tasks.length === 1 ? 'task' : 'tasks'} in progress. Show them.`">
            <LoaderCircle class="size-4 shrink-0 animate-spin motion-reduce:animate-none" aria-hidden="true" />
            <span class="truncate text-[13px] font-medium">{{ tasks[0]!.label }}</span>
            <span v-if="tasks.length > 1" class="shrink-0 rounded-full bg-background/15 px-2 py-0.5 text-[12px] font-semibold tabular-nums">+{{ tasks.length - 1 }}</span>
          </button>
        </DropdownMenuTrigger>
        <DropdownMenuContent side="top" align="center" :side-offset="10" class="w-[min(380px,calc(100vw-24px))] p-0">
          <p class="border-b px-4 py-3 font-semibold">In progress · {{ tasks.length }}</p>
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
          <p class="border-t px-4 py-2.5 text-xs text-muted-foreground">A message pops up when each one finishes.</p>
        </DropdownMenuContent>
      </DropdownMenu>
    </div>
  </Transition>
</template>
