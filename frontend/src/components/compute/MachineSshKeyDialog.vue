<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { computed, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'

import FormField from '@/components/forms/FormField.vue'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { errorMessage, fieldErrors } from '@/lib/api'
import { computeApi, type Machine } from '@/lib/compute'
import { startTask } from '@/lib/tasks'

/** Puts another SSH key on a stopped machine (CloudStack's resetSSHKeyForVirtualMachine); it applies when it next starts. */
const props = defineProps<{ org: string; machine: Machine }>()
const open = defineModel<boolean>('open', { required: true })
const emit = defineEmits<{ updated: [machine: Machine] }>()
const { data: keys } = useQuery({ queryKey: computed(() => ['ssh-keys', props.org, props.machine.project.id]), queryFn: () => computeApi.sshKeys(props.org, props.machine.project.id), enabled: open })
const chosen = ref('')
const error = ref('')
const busy = ref(false)
watch(open, (o) => { if (o) { chosen.value = ''; error.value = '' } })
async function save(): Promise<void> {
  busy.value = true
  error.value = ''
  try {
    const m = await computeApi.resetSshKey(props.org, props.machine.id, chosen.value)
    startTask(`Resetting the SSH key of ${props.machine.name}`)
    emit('updated', m)
    open.value = false
  } catch (e) {
    error.value = fieldErrors(e)?.ssh_key_id ?? errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent class="sm:max-w-md">
      <DialogHeader>
        <DialogTitle>Reset the SSH key of {{ machine.name }}</DialogTitle>
        <DialogDescription>The key you choose replaces <span class="font-semibold">{{ machine.ssh_key_name ?? 'its key' }}</span> for {{ machine.image.access.username }}. It applies when you next start the machine.</DialogDescription>
      </DialogHeader>
      <form class="flex flex-col gap-4" @submit.prevent="save">
        <FormField id="reset-key" label="SSH key" :error="error">
          <Select v-model="chosen">
            <SelectTrigger id="reset-key" class="data-[size=default]:h-10 w-full"><SelectValue placeholder="Choose a key" /></SelectTrigger>
            <SelectContent empty="No SSH keys yet.">
              <SelectItem v-for="k in keys ?? []" :key="k.id" :value="k.id"><span class="font-semibold">{{ k.name }}</span> <span class="font-mono text-xs text-muted-foreground">{{ k.fingerprint.slice(0, 24) }}…</span></SelectItem>
            </SelectContent>
          </Select>
        </FormField>
        <p class="text-[13px] text-muted-foreground">Not in the list? <RouterLink :to="{ name: 'ssh-keys.index' }" class="font-semibold text-primary hover:underline">Add an SSH key</RouterLink> first.</p>
        <DialogFooter>
          <Button type="button" variant="outline" @click="open = false">Cancel</Button>
          <Button type="submit" :disabled="busy || !chosen">{{ busy ? 'Resetting…' : 'Reset SSH key' }}</Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
</template>
