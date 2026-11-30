<script setup lang="ts">
import { ref, watch } from 'vue'

import FormField from '@/components/forms/FormField.vue'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Textarea } from '@/components/ui/textarea'
import { errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { computeApi, type SshKey } from '@/lib/compute'

/** Adds a public key to the organization. Only the public half (.pub) is accepted; the server checks it. */
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{ org: string }>()
const emit = defineEmits<{ added: [SshKey] }>()

const name = ref('')
const key = ref('')
const errors = ref<FieldErrors>({})
const failure = ref('')
const busy = ref(false)
// A fresh form each time it opens.
watch(open, (isOpen) => {
  if (!isOpen) return
  name.value = ''
  key.value = ''
  errors.value = {}
  failure.value = ''
})
// Fill the name from the key's comment (e.g. "you@laptop") when it is left empty.
watch(key, (k) => {
  const comment = k.trim().split(/\s+/)[2]
  if (!name.value && comment) name.value = comment.slice(0, 60)
})

async function save(): Promise<void> {
  busy.value = true
  errors.value = {}
  failure.value = ''
  try {
    emit('added', await computeApi.addSshKey(props.org, name.value.trim(), key.value.trim()))
    open.value = false
  } catch (error) {
    errors.value = fieldErrors(error) ?? {}
    if (!Object.keys(errors.value).length) failure.value = errorMessage(error)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent class="sm:max-w-lg">
      <DialogHeader>
        <DialogTitle>Add an SSH key</DialogTitle>
        <DialogDescription>Paste your public key, the contents of a file like <span class="font-mono">~/.ssh/id_ed25519.pub</span>. Never paste the private key.</DialogDescription>
      </DialogHeader>
      <form class="flex min-w-0 flex-col gap-4" @submit.prevent="save">
        <p v-if="failure" class="text-sm font-medium text-destructive">{{ failure }}</p>
        <FormField id="ssh-public-key" label="Public key" :error="errors.public_key">
          <!-- A key is one very long word: fixed sizing and breaking anywhere keep it inside the dialog. -->
          <Textarea id="ssh-public-key" v-model="key" rows="5" class="max-h-48 min-w-0 resize-none font-mono text-xs break-all [field-sizing:fixed]" placeholder="ssh-ed25519 AAAAC3Nza… you@laptop" spellcheck="false" :aria-invalid="!!errors.public_key" />
        </FormField>
        <FormField id="ssh-key-name" label="Name" :error="errors.name" hint="So you can tell your keys apart.">
          <Input id="ssh-key-name" v-model="name" class="h-10" placeholder="work laptop" :aria-invalid="!!errors.name" />
        </FormField>
        <DialogFooter>
          <Button type="button" variant="outline" @click="open = false">Cancel</Button>
          <Button type="submit" :disabled="busy || !key.trim()">{{ busy ? 'Adding…' : 'Add key' }}</Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
</template>
