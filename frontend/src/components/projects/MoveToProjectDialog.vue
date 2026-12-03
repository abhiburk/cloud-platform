<script setup lang="ts">
import { computed, ref, watch } from 'vue'

import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { useProjects } from '@/lib/projects'

/** Choose another project to move something to; `what` says what goes with it. */
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{ org: string; name: string; currentProjectId: string; what: string; busy?: boolean; error?: string }>()
const emit = defineEmits<{ move: [projectId: string] }>()
const { projects } = useProjects(computed(() => props.org))
const others = computed(() => projects.value.filter((p) => p.id !== props.currentProjectId))
const target = ref('')
watch(open, (o) => { if (o) target.value = others.value[0]?.id ?? '' })
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent class="sm:max-w-md">
      <DialogHeader>
        <DialogTitle>Move {{ name }} to another project</DialogTitle>
        <DialogDescription>{{ what }} Nothing restarts and billing goes on as it is; its costs count in the new project from now.</DialogDescription>
      </DialogHeader>
      <p v-if="!others.length" class="text-sm text-muted-foreground">There is no other project yet. Create one in Projects first.</p>
      <Select v-else v-model="target">
        <SelectTrigger class="data-[size=default]:h-10 w-full" aria-label="Project"><SelectValue placeholder="Choose a project" /></SelectTrigger>
        <SelectContent>
          <SelectItem v-for="p in others" :key="p.id" :value="p.id">{{ p.name }}</SelectItem>
        </SelectContent>
      </Select>
      <p v-if="error" class="text-sm font-medium text-destructive">{{ error }}</p>
      <DialogFooter>
        <Button type="button" variant="outline" @click="open = false">Cancel</Button>
        <Button :disabled="busy || !target" @click="emit('move', target)">{{ busy ? 'Moving…' : 'Move' }}</Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>
