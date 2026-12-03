<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { MoreHorizontal, Trash2 } from 'lucide-vue-next'
import { ref } from 'vue'
import { toast } from 'vue-sonner'

import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { errorMessage } from '@/lib/api'
import { networkApi, type Network } from '@/lib/compute'

/** A network's actions: delete (confirmed; only an empty network). As a "⋯" menu or a button. */
const props = defineProps<{ org: string; network: Network; variant?: 'menu' | 'button' }>()
const emit = defineEmits<{ deleted: [Network] }>()
const queries = useQueryClient()
const busy = ref(false)
const confirmOpen = ref(false)

async function remove(): Promise<void> {
  busy.value = true
  try {
    const n = await networkApi.destroy(props.org, props.network.id)
    await queries.invalidateQueries({ queryKey: ['networks', props.org] })
    queries.setQueryData(['network', props.org, n.id], { ...props.network, ...n })
    emit('deleted', n)
    toast.success(`Deleting ${props.network.name}`)
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div v-if="network.kind !== 'shared' && ['allocated', 'implemented'].includes(network.status)">
    <Button v-if="variant === 'button'" variant="outline" class="bg-card text-destructive shadow-none hover:text-destructive" :disabled="busy" @click="confirmOpen = true"><Trash2 class="size-4" aria-hidden="true" />Delete</Button>
    <DropdownMenu v-else>
      <DropdownMenuTrigger as-child>
        <Button variant="ghost" size="icon" class="relative z-10 size-8" :aria-label="`Actions for ${network.name}`" :disabled="busy"><MoreHorizontal class="size-4" aria-hidden="true" /></Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" class="w-44">
        <DropdownMenuItem class="text-destructive focus:text-destructive" @select="confirmOpen = true"><Trash2 class="size-4" aria-hidden="true" />Delete…</DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
    <ConfirmDialog
      v-model:open="confirmOpen"
      :title="`Delete ${network.name}?`"
      :description="`Its router${network.source_nat_ip ? ` and outbound address ${network.source_nat_ip}` : ''} go with it, and its charges stop. A network with machines can't be deleted: destroy them first.${network.paid_monthly ? ' It is paid monthly for a year: deleting it now ends that year early, and leaving early may cost the remaining instalments.' : ''}`"
      confirm="Delete network"
      destructive
      @confirmed="remove"
    />
  </div>
</template>
