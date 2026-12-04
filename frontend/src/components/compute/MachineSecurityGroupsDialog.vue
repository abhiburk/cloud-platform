<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { computed, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'

import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { errorMessage, fieldErrors } from '@/lib/api'
import { computeApi, securityGroupApi, type Machine } from '@/lib/compute'
import { startTask } from '@/lib/tasks'

/** A stopped machine's security groups (CloudStack's Change security groups): its project's groups in its region. */
const props = defineProps<{ org: string; machine: Machine }>()
const open = defineModel<boolean>('open', { required: true })
const emit = defineEmits<{ updated: [machine: Machine] }>()
const { data } = useQuery({ queryKey: computed(() => ['security-groups', props.org, props.machine.region.id, props.machine.project.id]), queryFn: () => securityGroupApi.list(props.org, { region_id: props.machine.region.id, project_id: props.machine.project.id }), enabled: open })
const groups = computed(() => data.value ?? [])
const chosen = ref<string[]>([])
const error = ref('')
const busy = ref(false)
watch(open, (o) => { if (o) { chosen.value = props.machine.security_groups.map((g) => g.id); error.value = '' } })
const toggle = (id: string, on: boolean) => { chosen.value = on ? [...new Set([...chosen.value, id])] : chosen.value.filter((x) => x !== id) }
async function save(): Promise<void> {
  busy.value = true
  error.value = ''
  try {
    const m = await computeApi.setSecurityGroups(props.org, props.machine.id, chosen.value)
    startTask(`Changing the security groups of ${props.machine.name}`)
    emit('updated', m)
    open.value = false
  } catch (e) {
    error.value = fieldErrors(e)?.security_group_ids ?? errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent class="sm:max-w-md">
      <DialogHeader><DialogTitle>Change security groups of {{ machine.name }}</DialogTitle><DialogDescription>Their rules apply when it next starts. None chosen: the cloud's default group.</DialogDescription></DialogHeader>
      <form class="flex flex-col gap-3" @submit.prevent="save">
        <p v-if="error" class="rounded-xl bg-destructive/10 p-3 text-[13px] text-destructive" role="alert">{{ error }}</p>
        <p v-if="data && !groups.length" class="text-sm text-muted-foreground">No security groups in this project and region. <RouterLink :to="{ name: 'security-groups.index' }" class="font-semibold text-primary hover:underline">Make one</RouterLink>.</p>
        <label v-for="g in groups" :key="g.id" class="flex items-start gap-3 rounded-xl border p-3">
          <Checkbox :model-value="chosen.includes(g.id)" class="mt-0.5" @update:model-value="(v) => toggle(g.id, v === true)" />
          <span class="text-sm"><span class="block font-mono font-semibold">{{ g.name }}</span><span class="block text-[13px] text-muted-foreground">{{ g.description ?? `${g.rules.length} rules` }}</span></span>
        </label>
        <DialogFooter>
          <Button type="button" variant="outline" @click="open = false">Cancel</Button>
          <Button type="submit" :disabled="busy">{{ busy ? 'Saving…' : 'Save' }}</Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
</template>
