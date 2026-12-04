<script setup lang="ts">
import { ref, watch } from 'vue'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Textarea } from '@/components/ui/textarea'
import { errorMessage, fieldErrors } from '@/lib/api'
import { startTask } from '@/lib/tasks'

/** A network's, VPC's or ACL list's name and description (sent to the cloud); a network's range stays as it was made. */
const props = defineProps<{ what: 'network' | 'VPC' | 'ACL list'; name: string; description: string | null; cidr: string | null; save: (body: { name: string; description: string | null }) => Promise<unknown> }>()
const open = defineModel<boolean>('open', { required: true })
const form = ref({ name: '', description: '' })
const errors = ref<Record<string, string>>({})
const busy = ref(false)
watch(open, (o) => { if (o) { form.value = { name: props.name, description: props.description ?? '' }; errors.value = {} } })
async function submit(): Promise<void> {
  busy.value = true
  errors.value = {}
  try {
    await props.save({ name: form.value.name.trim(), description: form.value.description.trim() || null })
    // An ACL list's edit is done when the call returns; a network's or VPC's runs on as a task.
    if (props.what === 'ACL list') toast.success(`Updated ACL list ${form.value.name.trim()}`)
    else startTask(`Updating ${props.what} ${form.value.name.trim()}`)
    open.value = false
  } catch (e) {
    errors.value = fieldErrors(e) ?? {}
    if (!Object.keys(errors.value).length) toast.error(errorMessage(e))
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent class="sm:max-w-md">
      <DialogHeader><DialogTitle>Edit {{ what }}</DialogTitle><DialogDescription>Its name and description, here and in the cloud.</DialogDescription></DialogHeader>
      <form class="flex flex-col gap-4" @submit.prevent="submit">
        <FormField id="net-name" label="Name" :error="errors.name"><Input id="net-name" v-model="form.name" class="h-10 font-mono" maxlength="63" /></FormField>
        <FormField id="net-desc" label="Description" optional :error="errors.description"><Textarea id="net-desc" v-model="form.description" rows="2" maxlength="255" /></FormField>
        <FormField v-if="cidr" id="net-cidr" label="Range (CIDR)" hint="A range can't change once the network is made; make a new network for another one.">
          <Input id="net-cidr" :model-value="cidr" class="h-10 font-mono" disabled />
        </FormField>
        <DialogFooter>
          <Button type="button" variant="outline" @click="open = false">Cancel</Button>
          <Button type="submit" :disabled="busy || !form.name.trim()">{{ busy ? 'Saving…' : 'Save' }}</Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
</template>
