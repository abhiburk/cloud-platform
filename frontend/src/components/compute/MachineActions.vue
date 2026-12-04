<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { ChevronDown, Copy, KeyRound, Link2, MoreHorizontal, Play, Power, RotateCw, SquareTerminal, Trash2 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { Input } from '@/components/ui/input'
import { errorMessage, fieldErrors } from '@/lib/api'
import { billingApi, useAccountStatus } from '@/lib/billing'
import { computeApi, type Machine } from '@/lib/compute'
import { dateText } from '@/lib/dates'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'
import { startTask } from '@/lib/tasks'

/**
 * A machine's actions, as a toolbar (detail page: power buttons, the page's own buttons, then "More" with the page's
 * items and Destroy) or a "⋯" menu (cards), with the same confirmations everywhere:
 * start runs at once (nothing is lost or charged differently); stop and reboot ask first (they interrupt what runs);
 * destroy asks for the machine's name (it cannot be undone).
 */
const props = defineProps<{ org: string; machine: Machine; variant: 'buttons' | 'menu'; attachments?: number }>()
const emit = defineEmits<{ updated: [Machine] }>()
const queries = useQueryClient()

const busy = ref(false)
const { blocked } = useAccountStatus()   // restricted or suspended: starting is refused
const can = computed(() => ({
  start: props.machine.status === 'stopped',
  stop: props.machine.status === 'running',
  console: props.machine.status === 'running' && auth.can('resources.manage'),
  reboot: props.machine.status === 'running',
  destroy: ['running', 'stopped'].includes(props.machine.status),
}))
const anything = computed(() => Object.values(can.value).some(Boolean))

async function done(machine: Machine): Promise<void> {
  emit('updated', machine)
  queries.setQueryData(['machine', props.org, machine.id], machine)
  await queries.invalidateQueries({ queryKey: ['machines', props.org] })
}
// The console: a short-lived URL asked for at the click. The tab opens first (a tab opened after waiting is blocked).
async function openConsole(): Promise<void> {
  const tab = window.open('about:blank', '_blank')
  try {
    const url = await computeApi.console(props.org, props.machine.id)
    if (tab) {
      tab.opener = null
      tab.location.href = url
    } else window.location.href = url
  } catch (e) {
    tab?.close()
    toast.error(errorMessage(e))
  }
}
async function copyConsoleUrl(): Promise<void> {
  try {
    await navigator.clipboard.writeText(await computeApi.console(props.org, props.machine.id))
    toast.success('Console URL copied', { description: 'It works for a short while only.' })
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
async function act(action: 'start' | 'stop' | 'reboot'): Promise<void> {
  busy.value = true
  try {
    await done(await computeApi.act(props.org, props.machine.id, action))
    startTask(`${{ start: 'Starting', stop: 'Stopping', reboot: 'Rebooting' }[action]} ${props.machine.name}`)
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    busy.value = false
  }
}

// Stop / reboot: a short confirmation that says what happens.
const confirming = ref<'stop' | 'reboot'>('stop')
const confirmOpen = ref(false)
const ask = (action: 'stop' | 'reboot') => { confirming.value = action; confirmOpen.value = true }
const confirmText = computed(() => confirming.value === 'stop'
  ? { title: `Stop ${props.machine.name}?`, description: 'The machine shuts down: anything running on it stops and unsaved work is lost. It is still charged while stopped (its disk and address stay reserved); start it again any time.', label: 'Stop machine' }
  : { title: `Reboot ${props.machine.name}?`, description: 'The machine restarts: anything running on it is interrupted for a minute or two. Nothing is deleted and billing does not change.', label: 'Reboot machine' })

// Templates that support it: a new password for the default user, set while stopped and shown once (we never keep it).
const canResetPassword = computed(() => props.machine.image.access.password_reset)
const resetOpen = ref(false)
const newPassword = ref<string | null>(null)
async function resetPassword(): Promise<void> {
  busy.value = true
  try {
    newPassword.value = await computeApi.resetPassword(props.org, props.machine.id)
    await queries.invalidateQueries({ queryKey: ['machine', props.org, props.machine.id] })
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    busy.value = false
  }
}
async function copyPassword(): Promise<void> {
  await navigator.clipboard.writeText(newPassword.value ?? '')
  toast.success('Password copied')
}

// Destroy: type the name.
const destroyOpen = ref(false)
// A year paid monthly ends early when the machine goes: CloudBill's exact fee for leaving now.
const auth = useAuth()
const { data: terms } = useQuery({
  queryKey: computed(() => ['billing-terms', props.org]),
  queryFn: () => billingApi.terms(props.org),
  enabled: computed(() => destroyOpen.value && props.machine.paid_monthly && auth.can('billing.view')),
})
const commitment = computed(() => terms.value?.find((t) => t.key === `machine:${props.machine.id}`)?.commitment ?? null)
const confirmName = ref('')
const destroyError = ref('')
function askDestroy(): void {
  confirmName.value = ''
  destroyError.value = ''
  destroyOpen.value = true
}
async function destroy(): Promise<void> {
  busy.value = true
  destroyError.value = ''
  try {
    await done(await computeApi.destroy(props.org, props.machine.id, confirmName.value.trim()))
    destroyOpen.value = false
    startTask(`Destroying ${props.machine.name}`)
  } catch (e) {
    destroyError.value = fieldErrors(e)?.confirm_name ?? errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div v-if="anything || variant === 'buttons'" class="flex shrink-0 gap-2">
    <template v-if="variant === 'buttons'">
      <Button v-if="can.start" variant="outline" class="shrink-0 bg-card shadow-none" :disabled="busy || machine.busy || blocked" :title="blocked ? 'Not while your account is restricted or suspended: see the notice at the top' : undefined" @click="act('start')"><Play class="size-4" aria-hidden="true" />Start</Button>
      <Button v-if="can.console" variant="outline" class="shrink-0 bg-card shadow-none" :disabled="busy || machine.busy" @click="openConsole"><SquareTerminal class="size-4" aria-hidden="true" />Console</Button>
      <Button v-if="can.reboot" variant="outline" class="shrink-0 bg-card shadow-none" :disabled="busy || machine.busy" @click="ask('reboot')"><RotateCw class="size-4" aria-hidden="true" />Reboot</Button>
      <Button v-if="can.stop" variant="outline" class="shrink-0 bg-card shadow-none" :disabled="busy || machine.busy" @click="ask('stop')"><Power class="size-4" aria-hidden="true" />Stop</Button>
      <slot name="buttons" />
      <!-- New actions go here, so the toolbar never grows past one row. -->
      <DropdownMenu>
        <DropdownMenuTrigger as-child>
          <Button variant="outline" class="shrink-0 bg-card shadow-none" :disabled="busy || machine.busy">More<ChevronDown class="size-4" aria-hidden="true" /></Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end" class="w-56">
          <slot name="more" />
          <DropdownMenuItem v-if="can.console" @select="copyConsoleUrl"><Link2 class="size-4" aria-hidden="true" />Copy console URL</DropdownMenuItem>
          <DropdownMenuItem v-if="canResetPassword && can.destroy" :disabled="!can.start" @select="resetOpen = true">
            <KeyRound class="size-4" aria-hidden="true" /><span>Reset password…<span v-if="!can.start" class="block text-xs text-muted-foreground">Stop the machine first</span></span>
          </DropdownMenuItem>
          <template v-if="can.destroy">
            <DropdownMenuSeparator />
            <DropdownMenuItem class="text-destructive focus:text-destructive" @select="askDestroy"><Trash2 class="size-4" aria-hidden="true" />Destroy…</DropdownMenuItem>
          </template>
        </DropdownMenuContent>
      </DropdownMenu>
    </template>
    <DropdownMenu v-else>
      <DropdownMenuTrigger as-child>
        <Button variant="ghost" size="icon" class="relative z-10 size-8" :aria-label="`Actions for ${machine.name}`" :disabled="busy || machine.busy"><MoreHorizontal class="size-4" aria-hidden="true" /></Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" class="w-44">
        <DropdownMenuItem v-if="can.start" :disabled="blocked" @select="act('start')"><Play class="size-4" aria-hidden="true" />Start</DropdownMenuItem>
        <DropdownMenuItem v-if="can.console" @select="openConsole"><SquareTerminal class="size-4" aria-hidden="true" />Console</DropdownMenuItem>
        <DropdownMenuItem v-if="can.reboot" @select="ask('reboot')"><RotateCw class="size-4" aria-hidden="true" />Reboot…</DropdownMenuItem>
        <DropdownMenuItem v-if="can.stop" @select="ask('stop')"><Power class="size-4" aria-hidden="true" />Stop…</DropdownMenuItem>
        <template v-if="can.destroy">
          <DropdownMenuSeparator />
          <DropdownMenuItem class="text-destructive focus:text-destructive" @select="askDestroy"><Trash2 class="size-4" aria-hidden="true" />Destroy…</DropdownMenuItem>
        </template>
      </DropdownMenuContent>
    </DropdownMenu>

    <ConfirmDialog v-model:open="resetOpen" :title="`Reset the password of ${machine.name}?`" confirm="Reset password" :destructive="false"
      :description="`We set a new password for ${machine.image.access.username} and show it to you once. The old one stops working when the machine next starts.`" @confirmed="resetPassword" />
    <Dialog :open="newPassword !== null" @update:open="(o) => { if (!o) newPassword = null }">
      <DialogContent class="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>New password for {{ machine.image.access.username }}</DialogTitle>
          <DialogDescription>Shown this once. We don't keep it, so copy it somewhere safe now. It works once you start the machine.</DialogDescription>
        </DialogHeader>
        <code class="rounded-xl bg-muted px-4 py-3 font-mono text-lg tracking-wide break-all">{{ newPassword }}</code>
        <DialogFooter>
          <Button variant="outline" @click="copyPassword"><Copy class="size-4" aria-hidden="true" />Copy</Button>
          <Button @click="newPassword = null">I've saved it</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
    <ConfirmDialog v-model:open="confirmOpen" :title="confirmText.title" :description="confirmText.description" :confirm="confirmText.label" @confirmed="act(confirming)" />

    <Dialog v-model:open="destroyOpen">
      <DialogContent class="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>Destroy {{ machine.name }}?</DialogTitle>
          <DialogDescription>
            The machine and everything on its boot disk are deleted for good<template v-if="machine.public_ip">, and {{ machine.public_ip }} is released</template>.
            Charges stop once it is gone.<template v-if="attachments"> Its {{ attachments === 1 ? 'volume is' : `${attachments} volumes are` }} kept, detached, and stay billed until you delete {{ attachments === 1 ? 'it' : 'them' }}.</template>
          </DialogDescription>
        </DialogHeader>
        <p v-if="machine.paid_monthly" class="rounded-xl bg-warning px-3 py-2 text-[13px] text-warning-foreground">
          It is paid monthly for a year<template v-if="commitment?.term"> until {{ dateText(commitment.term.end) }}</template>. Destroying it now ends that year early<template v-if="commitment?.early_termination_fee_now && Number(commitment.early_termination_fee_now.amount) > 0">:
            <span class="font-mono font-semibold">{{ formatMoney(commitment.early_termination_fee_now.amount, commitment.early_termination_fee_now.currency) }}</span> plus tax goes on your next invoice</template>.
        </p>
        <form class="flex flex-col gap-3" @submit.prevent="destroy">
          <label :for="`confirm-name-${machine.id}`" class="text-sm">Type <span class="font-mono font-semibold">{{ machine.name }}</span> to confirm</label>
          <Input :id="`confirm-name-${machine.id}`" v-model="confirmName" class="h-10 font-mono" autocomplete="off" spellcheck="false" :aria-invalid="!!destroyError" />
          <p v-if="destroyError" class="text-sm font-medium text-destructive">{{ destroyError }}</p>
          <DialogFooter>
            <Button type="button" variant="outline" @click="destroyOpen = false">Cancel</Button>
            <Button type="submit" class="bg-destructive text-white hover:bg-destructive/90" :disabled="busy || confirmName.trim() !== machine.name">Destroy machine</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  </div>
</template>
