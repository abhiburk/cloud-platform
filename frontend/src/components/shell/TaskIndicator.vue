<script setup lang="ts">
import { CircleCheck, LoaderCircle, OctagonX } from 'lucide-vue-next'
import { computed, onBeforeUnmount } from 'vue'
import { RouterLink } from 'vue-router'

import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet'
import { agoText } from '@/lib/dates'
import { finishedTasks, runningTasks, tasksDrawer, useCloudTasks } from '@/lib/tasks'
import { useAuth } from '@/stores/auth'

/** Watches the organization's cloud work (shown in the toasts) and lists it in a drawer: running, then what ended lately. */
const auth = useAuth()
const { stop } = useCloudTasks(computed(() => auth.organization?.id))
onBeforeUnmount(stop)
</script>

<template>
  <Sheet v-model:open="tasksDrawer">
    <SheetContent side="right" class="w-full gap-0 sm:max-w-sm">
      <SheetHeader class="border-b"><SheetTitle>Tasks</SheetTitle><SheetDescription>Cloud work in progress, and what finished lately.</SheetDescription></SheetHeader>
      <div class="flex flex-col gap-5 overflow-y-auto p-4">
        <section class="flex flex-col gap-1">
          <h3 class="px-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase">In progress · {{ runningTasks.length }}</h3>
          <p v-if="!runningTasks.length" class="px-2 py-1.5 text-sm text-muted-foreground">Nothing running.</p>
          <RouterLink v-for="t in runningTasks" :key="t.key" :to="t.href" class="flex items-start gap-3 rounded-lg p-2 hover:bg-muted" @click="tasksDrawer = false">
            <LoaderCircle class="mt-0.5 size-4 shrink-0 animate-spin text-primary motion-reduce:animate-none" aria-hidden="true" />
            <span class="min-w-0"><span class="block truncate text-sm font-medium">{{ t.label }}</span><span class="block text-xs text-muted-foreground">Started {{ agoText(t.since) }}</span></span>
          </RouterLink>
        </section>
        <section v-if="finishedTasks.length" class="flex flex-col gap-1">
          <h3 class="px-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase">Finished</h3>
          <RouterLink v-for="t in finishedTasks" :key="t.key + t.at" :to="t.href" class="flex items-start gap-3 rounded-lg p-2 hover:bg-muted" @click="tasksDrawer = false">
            <component :is="t.ok ? CircleCheck : OctagonX" class="mt-0.5 size-4 shrink-0" :class="t.ok ? 'text-success-foreground' : 'text-destructive'" aria-hidden="true" />
            <span class="min-w-0"><span class="block truncate text-sm font-medium">{{ t.label }}</span>
              <span class="block text-xs" :class="t.ok ? 'text-muted-foreground' : 'text-destructive'">{{ t.ok ? 'Done' : `Failed${t.message ? `: ${t.message}` : ''}` }} · {{ agoText(t.at) }}</span></span>
          </RouterLink>
        </section>
      </div>
    </SheetContent>
  </Sheet>
</template>
