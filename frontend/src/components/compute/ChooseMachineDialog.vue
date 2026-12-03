<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { computed, ref, watch } from 'vue'

import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { ALL_LIVE, computeApi } from '@/lib/compute'

/** Picks a running or stopped machine in one region (for attaching a volume or assigning an address). */
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{ org: string; regionId: string; projectId?: string; title: string; description: string; confirm: string; busy?: boolean; error?: string }>()
const emit = defineEmits<{ chosen: [machineId: string] }>()

const { data } = useQuery({ queryKey: computed(() => ['machines', props.org, 'live', props.projectId]), queryFn: () => computeApi.machines(props.org, { ...ALL_LIVE, project_id: props.projectId }), enabled: open })
const machines = computed(() => (data.value?.data ?? []).filter((m) => m.region.id === props.regionId && ['running', 'stopped'].includes(m.status)))
const chosen = ref('')
watch(machines, (list) => { if (!list.some((m) => m.id === chosen.value)) chosen.value = list[0]?.id ?? '' }, { immediate: true })
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent class="sm:max-w-md">
      <DialogHeader>
        <DialogTitle>{{ title }}</DialogTitle>
        <DialogDescription>{{ description }}</DialogDescription>
      </DialogHeader>
      <p v-if="data && !machines.length" class="text-sm text-muted-foreground">No running or stopped machines in this region.</p>
      <Select v-else v-model="chosen">
        <SelectTrigger class="data-[size=default]:h-10 w-full" aria-label="Machine"><SelectValue placeholder="Choose a machine" /></SelectTrigger>
        <SelectContent empty="No machines in this region to attach to."><SelectItem v-for="m in machines" :key="m.id" :value="m.id">{{ m.name }} · {{ m.status }}</SelectItem></SelectContent>
      </Select>
      <p v-if="error" class="text-sm font-medium text-destructive">{{ error }}</p>
      <DialogFooter>
        <Button type="button" variant="outline" @click="open = false">Cancel</Button>
        <Button :disabled="busy || !chosen" @click="emit('chosen', chosen)">{{ confirm }}</Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>
