<script setup lang="ts">
import {
  AlertDialog,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/components/ui/alert-dialog'
import { Button } from '@/components/ui/button'

/** Asks before something that cannot be undone. */
const open = defineModel<boolean>('open', { required: true })
defineProps<{ title: string; description: string; confirm: string; destructive?: boolean }>()
const emit = defineEmits<{ confirmed: [] }>()

// Confirm first, then close: callers that clear their pending action on close would otherwise lose it.
function confirmIt() {
  emit('confirmed')
  open.value = false
}
</script>

<template>
  <AlertDialog v-model:open="open">
    <AlertDialogContent>
      <AlertDialogHeader>
        <AlertDialogTitle>{{ title }}</AlertDialogTitle>
        <AlertDialogDescription>{{ description }}</AlertDialogDescription>
      </AlertDialogHeader>
      <AlertDialogFooter>
        <AlertDialogCancel>Cancel</AlertDialogCancel>
        <Button :class="destructive ? 'bg-destructive text-white hover:bg-destructive/90' : ''" @click="confirmIt">{{ confirm }}</Button>
      </AlertDialogFooter>
    </AlertDialogContent>
  </AlertDialog>
</template>
