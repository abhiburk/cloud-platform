<script setup lang="ts">
import { ref, watch } from 'vue'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { errorMessage, fieldErrors } from '@/lib/api'
import { computeApi, type Machine } from '@/lib/compute'

/** A machine's names: its display name any time; its hostname only while it is stopped (as CloudStack asks). */
const props = defineProps<{ org: string; machine: Machine }>()
const open = defineModel<boolean>('open', { required: true })
const emit = defineEmits<{ updated: [machine: Machine] }>()
const name = ref('')
const displayName = ref('')
const errors = ref<Record<string, string>>({})
const failure = ref('')
const busy = ref(false)
watch(open, (o) => {
  if (!o) return
  name.value = props.machine.name
  displayName.value = props.machine.display_name ?? ''
  errors.value = {}
  failure.value = ''
})
async function save(): Promise<void> {
  busy.value = true
  errors.value = {}
  failure.value = ''
  try {
    const body: { name?: string; display_name: string | null } = { display_name: displayName.value.trim() || null }
    if (name.value.trim() !== props.machine.name) body.name = name.value.trim()
    const m = await computeApi.rename(props.org, props.machine.id, body)
    emit('updated', m)
    toast.success(`Saved the names of ${m.display_name ?? m.name}`)
    open.value = false
  } catch (e) {
    errors.value = fieldErrors(e) ?? {}
    if (!Object.keys(errors.value).length) failure.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent class="sm:max-w-md">
      <DialogHeader>
        <DialogTitle>Edit name</DialogTitle>
        <DialogDescription>The display name is what you see here; the hostname is the machine's name in the cloud.</DialogDescription>
      </DialogHeader>
      <form class="flex flex-col gap-4" @submit.prevent="save">
        <p v-if="failure" class="rounded-xl bg-destructive/10 p-3 text-[13px] text-destructive" role="alert">{{ failure }}</p>
        <FormField id="vm-display-name" label="Display name" optional :error="errors.display_name" hint="Free text, like Web server (production).">
          <Input id="vm-display-name" v-model="displayName" class="h-10" maxlength="100" :placeholder="machine.name" />
        </FormField>
        <FormField id="vm-hostname" label="Hostname" :error="errors.name"
          :hint="machine.status === 'stopped' ? 'Lower-case letters, digits and hyphens.' : 'Stop the machine to change its hostname.'">
          <Input id="vm-hostname" v-model="name" class="h-10 font-mono" maxlength="63" spellcheck="false" autocomplete="off" :disabled="machine.status !== 'stopped'" />
        </FormField>
        <DialogFooter>
          <Button type="button" variant="outline" @click="open = false">Cancel</Button>
          <Button type="submit" :disabled="busy">{{ busy ? 'Saving…' : 'Save' }}</Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
</template>
