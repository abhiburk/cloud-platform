<script setup lang="ts">
import { Info } from 'lucide-vue-next'
import { computed } from 'vue'

import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip'
import { useProjects } from '@/lib/projects'
import { useAuth } from '@/stores/auth'

/** A summary line: the project a new resource goes into; why, in a tooltip (the top bar's project; Default under "All projects"). */
const auth = useAuth()
const { target, currentId } = useProjects(computed(() => auth.organization?.id))
const why = computed(() => (currentId.value
  ? 'The project you work in. Change it in the top bar before creating.'
  : 'All projects is chosen in the top bar, so it goes into the default project. Choose a project there to create it elsewhere.'))
</script>

<template>
  <div class="flex items-center gap-3">
    <dt class="text-muted-foreground">Project</dt>
    <dd class="ml-auto flex items-center gap-1.5 text-right">
      {{ target?.name ?? '—' }}
      <Tooltip>
        <TooltipTrigger as-child>
          <button type="button" class="text-muted-foreground hover:text-foreground" :aria-label="why"><Info class="size-3.5" aria-hidden="true" /></button>
        </TooltipTrigger>
        <TooltipContent class="max-w-64">{{ why }}</TooltipContent>
      </Tooltip>
    </dd>
  </div>
</template>
