<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Copy, Play, Power, RotateCw, Trash2 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { toast } from 'vue-sonner'

import MachineStatusBadge from '@/components/compute/MachineStatusBadge.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage, fieldErrors } from '@/lib/api'
import { computeApi, memory, type Machine } from '@/lib/compute'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/** One machine: power actions, addresses, what it costs, and everything done to it. Polls while it is changing. */
const auth = useAuth()
const route = useRoute()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
const id = computed(() => String(route.params.id))
const canManage = computed(() => auth.can('resources.manage'))

const { data: machine, error } = useQuery({
  queryKey: computed(() => ['machine', org.value, id.value]),
  queryFn: () => computeApi.machine(org.value, id.value),
  refetchInterval: (q) => (q.state.data?.busy ? 3000 : false),
})

const acting = ref(false)
function updated(m: Machine): void {
  queries.setQueryData(['machine', org.value, id.value], m)
  queries.invalidateQueries({ queryKey: ['machines', org.value] })
}
async function act(action: 'start' | 'stop' | 'reboot'): Promise<void> {
  acting.value = true
  try {
    updated(await computeApi.act(org.value, id.value, action))
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    acting.value = false
  }
}

const destroying = ref(false)
const confirmName = ref('')
const destroyError = ref('')
async function destroy(): Promise<void> {
  acting.value = true
  destroyError.value = ''
  try {
    updated(await computeApi.destroy(org.value, id.value, confirmName.value.trim()))
    destroying.value = false
    toast.success(`Destroying ${machine.value?.name}`, { description: 'Charges stop once it is gone.' })
  } catch (e) {
    destroyError.value = fieldErrors(e)?.confirm_name ?? errorMessage(e)
  } finally {
    acting.value = false
  }
}

async function copy(text: string): Promise<void> {
  await navigator.clipboard.writeText(text)
  toast.success('Copied')
}
const when = (iso: string) => new Date(iso).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })
const actionLabel: Record<string, string> = { create: 'Create', start: 'Start', stop: 'Stop', reboot: 'Reboot', destroy: 'Destroy' }
const outcomeLabel: Record<string, string> = { requested: 'requested', succeeded: 'finished', failed: 'failed' }
</script>

<template>
  <div class="flex flex-col gap-6">
    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!machine" class="h-64 rounded-[22px]" />

    <template v-else>
      <section class="flex flex-wrap items-center gap-4 rounded-[22px] border bg-card p-6">
        <span class="flex size-14 shrink-0 items-center justify-center rounded-2xl bg-secondary font-mono text-lg font-bold text-primary">{{ machine.image.name.slice(0, 2) }}</span>
        <div class="min-w-0 flex-1">
          <div class="flex flex-wrap items-center gap-3">
            <h1 class="truncate font-mono text-2xl font-bold">{{ machine.name }}</h1>
            <MachineStatusBadge :status="machine.status" :busy="machine.busy" />
          </div>
          <p class="mt-1 text-sm text-muted-foreground">{{ machine.image.name }} · {{ machine.size.name }} {{ machine.size.cpu }} vCPU / {{ memory(machine.size.memory_mb) }} · {{ machine.region.name }}</p>
        </div>
        <div v-if="canManage && !['destroyed', 'failed', 'destroying'].includes(machine.status)" class="flex flex-wrap gap-2">
          <Button v-if="machine.status === 'stopped'" variant="outline" class="h-10" :disabled="acting" @click="act('start')"><Play class="size-4" aria-hidden="true" />Start</Button>
          <Button v-if="machine.status === 'running'" variant="outline" class="h-10" :disabled="acting" @click="act('reboot')"><RotateCw class="size-4" aria-hidden="true" />Reboot</Button>
          <Button v-if="machine.status === 'running'" variant="outline" class="h-10" :disabled="acting" @click="act('stop')"><Power class="size-4" aria-hidden="true" />Stop</Button>
          <Button variant="outline" class="h-10 text-destructive hover:text-destructive" :disabled="acting || machine.busy" @click="confirmName = ''; destroyError = ''; destroying = true"><Trash2 class="size-4" aria-hidden="true" />Destroy</Button>
        </div>
      </section>

      <Alert v-if="machine.status === 'failed'" variant="destructive">
        <AlertDescription>We couldn't create this machine: {{ machine.failure_message ?? 'the cloud reported an error.' }} Nothing was charged. <RouterLink :to="{ name: 'machine-create' }" class="font-semibold underline">Try again</RouterLink></AlertDescription>
      </Alert>
      <Alert v-else-if="machine.failure_message"><AlertDescription>The last action didn't work: {{ machine.failure_message }}</AlertDescription></Alert>
      <Alert v-if="machine.status === 'stopped'"><AlertDescription>A stopped machine is still charged, because its disk and address stay reserved. Destroy it to stop the charges.</AlertDescription></Alert>

      <div class="grid gap-4 lg:grid-cols-3">
        <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Addresses" hint="How this machine is reached." />
          <p v-if="['destroyed', 'failed'].includes(machine.status)" class="text-sm text-muted-foreground">{{ machine.status === 'failed' ? 'No addresses: the machine was never created.' : 'Released when the machine was destroyed.' }}</p>
          <template v-else>
          <div class="flex items-center gap-2"><span class="w-24 text-[13px] text-muted-foreground">Public IPv4</span>
            <span class="font-mono" :class="machine.public_ip ? '' : 'text-muted-foreground'">{{ machine.public_ip ?? (machine.public_ipv4 ? 'Assigned when ready' : 'None') }}</span>
            <button v-if="machine.public_ip" type="button" class="text-muted-foreground hover:text-foreground" aria-label="Copy public IP" @click="copy(machine.public_ip)"><Copy class="size-4" aria-hidden="true" /></button>
          </div>
          <div class="flex items-center gap-2"><span class="w-24 text-[13px] text-muted-foreground">Private IP</span><span class="font-mono">{{ machine.private_ip ?? '—' }}</span></div>
          <div v-if="machine.public_ip && machine.ssh_key_name" class="rounded-xl bg-muted p-3">
            <p class="text-[13px] text-muted-foreground">Sign in with your key "{{ machine.ssh_key_name }}"</p>
            <div class="mt-1 flex items-center gap-2"><code class="truncate font-mono text-sm">ssh root@{{ machine.public_ip }}</code>
              <button type="button" class="text-muted-foreground hover:text-foreground" aria-label="Copy SSH command" @click="copy(`ssh root@${machine.public_ip}`)"><Copy class="size-4" aria-hidden="true" /></button></div>
          </div>
          </template>
        </section>

        <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Size" hint="CPU, memory and boot disk." />
          <div class="grid grid-cols-3 gap-2 rounded-2xl bg-muted p-3 text-center">
            <div><p class="text-[11px] text-muted-foreground uppercase">vCPU</p><p class="font-mono font-semibold">{{ machine.size.cpu }}</p></div>
            <div><p class="text-[11px] text-muted-foreground uppercase">Memory</p><p class="font-mono font-semibold">{{ memory(machine.size.memory_mb) }}</p></div>
            <div><p class="text-[11px] text-muted-foreground uppercase">Disk</p><p class="font-mono font-semibold">{{ machine.size.disk_gb }} GB</p></div>
          </div>
          <p class="text-[13px] text-muted-foreground">{{ machine.region.name }}<template v-if="machine.region.location"> · {{ machine.region.location }}</template></p>
        </section>

        <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Price" hint="CloudBill's price for your account, before tax." />
          <template v-if="machine.price">
            <p><span class="font-mono text-2xl font-bold">{{ formatMoney(machine.price.amount.amount, machine.price.amount.currency) }}</span><span class="text-muted-foreground">/{{ machine.price.unit }}</span></p>
            <p v-if="machine.price.monthly" class="text-[13px] text-muted-foreground">≈ {{ formatMoney(machine.price.monthly.amount, machine.price.monthly.currency) }} for a month of use<template v-if="machine.public_ipv4">, plus the public IPv4 address</template>.</p>
          </template>
          <p v-else class="text-sm text-muted-foreground">{{ ['destroyed', 'failed'].includes(machine.status) ? 'No longer charged.' : 'Not available right now.' }}</p>
          <p v-if="machine.running_since" class="text-[13px] text-muted-foreground">Billed since {{ when(machine.running_since) }}<template v-if="machine.destroyed_at"> until {{ when(machine.destroyed_at) }}</template>.</p>
        </section>
      </div>

      <section class="rounded-[22px] border bg-card p-6">
        <SectionHeader title="Activity" hint="Everything done to this machine, newest first." />
        <ol class="mt-4 flex flex-col gap-3">
          <li v-for="(e, i) in machine.events ?? []" :key="i" class="flex flex-wrap items-baseline gap-x-3 text-sm">
            <span class="w-32 shrink-0 font-mono text-[13px] text-muted-foreground">{{ when(e.at) }}</span>
            <span :class="e.outcome === 'failed' ? 'text-destructive' : ''">{{ actionLabel[e.action] ?? e.action }} {{ outcomeLabel[e.outcome] ?? e.outcome }}<template v-if="e.message">: {{ e.message }}</template></span>
            <span v-if="e.user" class="text-muted-foreground">· {{ e.user }}</span>
          </li>
        </ol>
      </section>

      <Dialog v-model:open="destroying">
        <DialogContent class="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>Destroy {{ machine.name }}?</DialogTitle>
            <DialogDescription>The machine and everything on its disk are deleted for good<template v-if="machine.public_ip">, and {{ machine.public_ip }} is released</template>. Charges stop once it is gone.</DialogDescription>
          </DialogHeader>
          <form class="flex flex-col gap-3" @submit.prevent="destroy">
            <label for="confirm-name" class="text-sm">Type <span class="font-mono font-semibold">{{ machine.name }}</span> to confirm</label>
            <Input id="confirm-name" v-model="confirmName" class="h-10 font-mono" autocomplete="off" spellcheck="false" :aria-invalid="!!destroyError" />
            <p v-if="destroyError" class="text-sm font-medium text-destructive">{{ destroyError }}</p>
            <DialogFooter>
              <Button type="button" variant="outline" @click="destroying = false">Cancel</Button>
              <Button type="submit" class="bg-destructive text-white hover:bg-destructive/90" :disabled="acting || confirmName.trim() !== machine.name">Destroy machine</Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </template>
  </div>
</template>
