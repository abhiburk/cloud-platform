<script setup lang="ts">
import { ref, watch } from 'vue'

import NoticeBox from '@/components/layout/NoticeBox.vue'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { errorMessage, fieldErrors } from '@/lib/api'

/**
 * Delete after typing the resource's name (the API checks `confirm_name` too). `remove` gets the typed name; its error
 * is shown in the dialog, and the dialog closes when it succeeds.
 */
const props = defineProps<{ name: string; description: string; notice?: string; confirm: string; remove: (confirmName: string) => Promise<unknown> }>()
const open = defineModel<boolean>('open', { required: true })
const typed = ref('')
const error = ref('')
const busy = ref(false)
watch(open, (o) => { if (o) { typed.value = ''; error.value = '' } })

async function submit(): Promise<void> {
  busy.value = true
  error.value = ''
  try {
    await props.remove(typed.value.trim())
    open.value = false
  } catch (e) {
    error.value = fieldErrors(e)?.confirm_name ?? errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent class="sm:max-w-md">
      <DialogHeader>
        <DialogTitle>Delete {{ name }}?</DialogTitle>
        <DialogDescription>{{ description }}</DialogDescription>
      </DialogHeader>
      <NoticeBox v-if="notice">{{ notice }}</NoticeBox>
      <form class="flex flex-col gap-3" @submit.prevent="submit">
        <label for="confirm-delete-name" class="text-sm">Type <span class="font-mono font-semibold">{{ name }}</span> to confirm</label>
        <Input id="confirm-delete-name" v-model="typed" class="h-10 font-mono" autocomplete="off" spellcheck="false" :aria-invalid="!!error" />
        <p v-if="error" class="text-sm font-medium text-destructive">{{ error }}</p>
        <DialogFooter>
          <Button type="button" variant="outline" @click="open = false">Cancel</Button>
          <Button type="submit" variant="destructive" :disabled="busy || typed.trim() !== name">{{ confirm }}</Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
</template>
