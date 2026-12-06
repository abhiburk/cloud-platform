<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Layers, MoreHorizontal, Pause, Play, Terminal, Trash2 } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { toast } from 'vue-sonner'

import RuleFields from '@/components/autoscale/RuleFields.vue'
import CopyButton from '@/components/compute/CopyButton.vue'
import StatusBadge from '@/components/compute/StatusBadge.vue'
import FormField from '@/components/forms/FormField.vue'
import NoticeBox from '@/components/layout/NoticeBox.vue'
import RefreshButton from '@/components/layout/RefreshButton.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import SectionTabs from '@/components/layout/SectionTabs.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { Input } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { autoscaleApi, type GroupMember, type ScaleRule } from '@/lib/autoscale'
import { useSpend } from '@/lib/billing'
import { memory } from '@/lib/compute'
import { dateTimeText, sinceText } from '@/lib/dates'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/**
 * One autoscale group, laid out as a machine's page (docs/MACHINE_AUTOSCALING.md): toolbar (Pause/Resume, ⋯ Delete),
 * side panel (address, details, cost) and tabs Machines (members, a console each), Rules (size and rules), Billing.
 */
const auth = useAuth()
const route = useRoute()
const router = useRouter()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
const id = computed(() => String(route.params.group))
const canManage = computed(() => auth.can('resources.manage'))
const { data: group, error } = useQuery({
  queryKey: computed(() => ['autoscale-group', org.value, id.value]),
  queryFn: () => autoscaleApi.get(org.value, id.value),
  refetchInterval: (q) => (q.state.data?.busy ? 3000 : 30_000),   // members come and go with the load
})
const refresh = () => queries.invalidateQueries({ queryKey: ['autoscale-group', org.value, id.value] })
const tabs = [{ key: 'machines', label: 'Machines' }, { key: 'rules', label: 'Rules' }, { key: 'billing', label: 'Billing' }] as const
const tab = computed(() => tabs.find((t) => t.key === route.params.tab)?.key ?? 'machines')
const settled = computed(() => ['active', 'paused'].includes(group.value?.status ?? ''))
const address = computed(() => (group.value?.address && group.value.load_balancer ? `${group.value.address}:${group.value.load_balancer.public_port}` : null))
const current = computed(() => (group.value?.members ?? []).filter((m) => !m.removed_at))
const removed = computed(() => (group.value?.members ?? []).filter((m) => m.removed_at))
async function copy(text: string): Promise<void> {
  await navigator.clipboard.writeText(text)
  toast.success('Copied')
}

const acting = ref(false)
async function act(action: 'pause' | 'resume'): Promise<void> {
  acting.value = true
  try {
    queries.setQueryData(['autoscale-group', org.value, id.value], await autoscaleApi.act(org.value, id.value, action))
    toast.success(action === 'pause' ? 'Pausing scaling' : 'Resuming scaling')
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    acting.value = false
  }
}

// A member's console: a short-lived URL asked for at the click (the tab opens first, or the browser blocks it).
async function openConsole(m: GroupMember): Promise<void> {
  const win = window.open('about:blank', '_blank')
  try {
    const url = await autoscaleApi.console(org.value, id.value, m.id)
    if (win) {
      win.opener = null
      win.location.href = url
    } else window.location.href = url
  } catch (e) {
    win?.close()
    toast.error(errorMessage(e))
  }
}

// Rules: size and rules, saved together.
const form = ref({ min: 1, max: 1, up: { metric: 'cpu', threshold: 70, minutes: 3 } as ScaleRule, down: { metric: 'cpu', threshold: 30, minutes: 10 } as ScaleRule })
watch(() => group.value?.id, () => {
  const g = group.value
  if (g) form.value = { min: g.min_members, max: g.max_members, up: { metric: g.scale_up.metric, threshold: g.scale_up.threshold, minutes: g.scale_up.minutes },
    down: { metric: g.scale_down.metric, threshold: g.scale_down.threshold, minutes: g.scale_down.minutes } }
}, { immediate: true })
const errors = ref<FieldErrors>({})
const saving = ref(false)
async function save(): Promise<void> {
  saving.value = true
  errors.value = {}
  try {
    const f = form.value
    queries.setQueryData(['autoscale-group', org.value, id.value], await autoscaleApi.update(org.value, id.value, { min_members: f.min, max_members: f.max, scale_up: f.up, scale_down: f.down }))
    toast.success('Saving the rules')
  } catch (e) {
    errors.value = fieldErrors(e) ?? { max_members: errorMessage(e) }
  } finally {
    saving.value = false
  }
}

// Cost: spend since the last invoice (this group's machines).
const { data: spend } = useSpend(computed(() => auth.organization?.id), computed(() => auth.can('billing.view')))
const spent = computed(() => spend.value?.resources.find((r) => r.kind === 'autoscale' && r.id === id.value) ?? null)

// Delete: typed name.
const deleteOpen = ref(false)
const confirmName = ref('')
const deleteError = ref('')
const deleting = ref(false)
async function remove(): Promise<void> {
  deleting.value = true
  deleteError.value = ''
  try {
    await autoscaleApi.destroy(org.value, id.value, confirmName.value.trim())
    await queries.invalidateQueries({ queryKey: ['autoscale-groups', org.value] })
    toast.success(`Deleting autoscale group ${group.value?.name}`)
    await router.push({ name: 'autoscale.index' })
  } catch (e) {
    deleteError.value = fieldErrors(e)?.confirm_name ?? errorMessage(e)
  } finally {
    deleting.value = false
  }
}
</script>

<template>
  <div class="flex flex-col gap-5">
    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!group" class="h-64 rounded-[22px]" />
    <template v-else>
      <!-- One toolbar above everything, as on a machine's page: on the right, Refresh first, then the group's actions. -->
      <div class="-mx-1 flex min-h-10 items-center gap-2 overflow-x-auto px-1 py-0.5">
        <RefreshButton class="ml-auto" :refresh="refresh" />
        <template v-if="canManage && !['deleted', 'deleting', 'failed'].includes(group.status)">
          <Button v-if="group.status === 'paused'" variant="outline" class="bg-card shadow-none" :disabled="acting || group.busy" @click="act('resume')"><Play class="size-4" aria-hidden="true" />Resume</Button>
          <Button v-else variant="outline" class="bg-card shadow-none" :disabled="acting || !settled" @click="act('pause')"><Pause class="size-4" aria-hidden="true" />Pause</Button>
        </template>
        <DropdownMenu v-if="canManage && !['deleted', 'deleting'].includes(group.status)">
          <DropdownMenuTrigger as-child><Button variant="outline" size="icon" class="bg-card shadow-none" :aria-label="`Actions for ${group.name}`"><MoreHorizontal class="size-4" aria-hidden="true" /></Button></DropdownMenuTrigger>
          <DropdownMenuContent align="end" class="w-44">
            <DropdownMenuItem variant="destructive" @select="confirmName = ''; deleteError = ''; deleteOpen = true"><Trash2 class="size-4" aria-hidden="true" />Delete…</DropdownMenuItem>
          </DropdownMenuContent>
        </DropdownMenu>
      </div>
      <Alert v-if="group.status === 'failed'" variant="destructive"><AlertDescription>We couldn't create this group: {{ group.failure_message ?? 'the cloud reported an error.' }}
        <RouterLink :to="{ name: 'autoscale.create' }" class="font-semibold underline">Try again</RouterLink></AlertDescription></Alert>
      <Alert v-else-if="group.failure_message" variant="destructive"><AlertDescription>{{ group.failure_message }}</AlertDescription></Alert>
      <NoticeBox v-if="group.status === 'paused'">Scaling is paused: the group keeps the machines it has until you resume it.</NoticeBox>

      <div class="flex flex-wrap items-start gap-5">
        <aside class="min-w-0 flex-[1_1_300px] overflow-hidden rounded-[22px] border bg-card lg:max-w-[340px]">
          <div class="flex flex-col items-center gap-2.5 bg-muted px-6 py-6 text-center">
            <span class="flex size-14 items-center justify-center rounded-2xl bg-card text-primary"><Layers class="size-7" aria-hidden="true" /></span>
            <h1 class="max-w-full font-mono text-xl font-bold break-all">{{ group.name }}</h1>
            <StatusBadge :status="group.status" :busy="group.busy" />
          </div>
          <div class="flex flex-col gap-5 p-5 text-sm">
            <section class="flex flex-col gap-3">
              <h2 class="text-[12px] font-bold tracking-wider text-muted-foreground uppercase">Address</h2>
              <div class="flex items-center gap-2"><code class="min-w-0 truncate font-mono font-medium">{{ address ?? '—' }}</code><CopyButton v-if="address" :text="address" label="Copy address" @copy="copy" /></div>
              <p v-if="group.load_balancer" class="text-[12px] text-muted-foreground">To port {{ group.load_balancer.private_port }} on each machine</p>
            </section>
            <section class="flex flex-col gap-3 border-t pt-4">
              <h2 class="text-[12px] font-bold tracking-wider text-muted-foreground uppercase">Details</h2>
              <dl class="flex flex-col gap-3">
                <div><dt class="text-[12px] text-muted-foreground">Machines</dt><dd class="font-medium">{{ group.member_count }} now · {{ group.min_members }}–{{ group.max_members }}</dd></div>
                <div><dt class="text-[12px] text-muted-foreground">Each machine</dt><dd class="font-medium">{{ group.plan.name }} · {{ group.plan.cpu }} vCPU · {{ memory(group.plan.memory_mb) }}{{ group.boot_disk_gb ? ` · ${group.boot_disk_gb} GB disk` : '' }}</dd></div>
                <div><dt class="text-[12px] text-muted-foreground">Image</dt><dd class="font-medium">{{ group.image.name }}</dd></div>
                <div class="grid grid-cols-2 gap-3">
                  <div><dt class="text-[12px] text-muted-foreground">Region</dt><dd class="font-medium">{{ group.region.name }}</dd></div>
                  <div><dt class="text-[12px] text-muted-foreground">Network</dt><dd class="font-medium"><RouterLink :to="{ name: 'networks.show', params: { network: group.network.id } }" class="hover:underline">{{ group.network.name }}</RouterLink></dd></div>
                </div>
                <div v-if="group.ssh_key_name"><dt class="text-[12px] text-muted-foreground">SSH key</dt><dd class="font-medium">{{ group.ssh_key_name }}</dd></div>
                <div><dt class="text-[12px] text-muted-foreground">Created</dt><dd class="font-medium">{{ dateTimeText(group.created_at) }}</dd></div>
              </dl>
            </section>
            <section class="flex flex-col gap-3 border-t pt-4">
              <h2 class="text-[12px] font-bold tracking-wider text-muted-foreground uppercase">Cost</h2>
              <dl v-if="group.cost" class="flex flex-col gap-3">
                <div><dt class="text-[12px] text-muted-foreground">Now, {{ group.member_count }} machines</dt><dd class="font-mono font-medium">{{ formatMoney(group.cost.per_hour, group.cost.currency) }}/h</dd></div>
                <div><dt class="text-[12px] text-muted-foreground">{{ group.min_members }} to {{ group.max_members }} machines</dt><dd class="font-mono font-medium">{{ formatMoney(group.cost.min_per_hour, group.cost.currency) }} – {{ formatMoney(group.cost.max_per_hour, group.cost.currency) }}/h</dd></div>
                <div v-if="spent"><dt class="text-[12px] text-muted-foreground">Since last invoice</dt><dd class="font-mono font-medium">{{ formatMoney(spent.amount.amount, spent.amount.currency) }}</dd></div>
              </dl>
              <p v-else class="text-[13px] text-muted-foreground">No cost shown.</p>
            </section>
          </div>
        </aside>

        <main class="flex min-w-0 flex-[999_1_560px] flex-col gap-4">
          <SectionTabs :model-value="tab" label="Autoscale group sections" :options="tabs.map((t) => ({ value: t.key, label: t.label, to: { name: 'autoscale.show', params: { group: group!.id, tab: t.key === 'machines' ? undefined : t.key } } }))" />

          <section v-if="tab === 'machines'" class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
            <SectionHeader title="Machines" hint="Made and removed by the group as its load changes. Removed ones are listed for 7 days." />
            <p v-if="!current.length" class="text-sm text-muted-foreground">{{ group.status === 'creating' ? 'Its machines start once its load balancer is ready.' : 'No machines right now.' }}</p>
            <div v-else class="overflow-x-auto">
              <table class="list-table min-w-[560px]">
                <thead><tr><th>Machine</th><th>State</th><th>Private IP</th><th>Joined</th><th><span class="sr-only">Actions</span></th></tr></thead>
                <tbody>
                  <tr v-for="m in current" :key="m.id">
                    <td class="font-mono font-semibold">{{ m.name }}</td>
                    <td><StatusBadge :status="m.state.toLowerCase()" /></td>
                    <td class="font-mono">{{ m.private_ip ?? '—' }}</td>
                    <td class="whitespace-nowrap" :title="dateTimeText(m.joined_at)">{{ sinceText(m.joined_at) }}</td>
                    <td class="text-right"><Button v-if="canManage" variant="ghost" size="icon-sm" :aria-label="`Console of ${m.name}`" title="Console" :disabled="m.state !== 'Running'" @click="openConsole(m)"><Terminal class="size-4" aria-hidden="true" /></Button></td>
                  </tr>
                </tbody>
              </table>
            </div>
            <details v-if="removed.length" class="text-sm">
              <summary class="cursor-pointer text-muted-foreground">{{ removed.length }} removed recently</summary>
              <ul class="mt-2 flex flex-col gap-1">
                <li v-for="m in removed" :key="m.id" class="flex gap-3 font-mono text-[13px] text-muted-foreground"><span>{{ m.name }}</span><span class="ml-auto">{{ dateTimeText(m.joined_at) }} → {{ dateTimeText(m.removed_at!) }}</span></li>
              </ul>
            </details>
          </section>

          <section v-else-if="tab === 'rules'" class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
            <SectionHeader title="Size and rules" hint="The rules use the machines' average. The group changes within the new size at once." />
            <form class="flex flex-col gap-4" @submit.prevent="save">
              <div class="grid max-w-sm grid-cols-2 gap-3">
                <FormField id="rules-min" label="Minimum machines" :error="errors.min_members"><Input id="rules-min" v-model.number="form.min" type="number" min="1" max="10" class="h-10" :disabled="!canManage || !settled" /></FormField>
                <FormField id="rules-max" label="Maximum machines" :error="errors.max_members"><Input id="rules-max" v-model.number="form.max" type="number" min="1" max="10" class="h-10" :disabled="!canManage || !settled" /></FormField>
              </div>
              <RuleFields id="rules-up" v-model="form.up" title="Add a machine when" word="above" :errors="errors" field="scale_up" />
              <RuleFields id="rules-down" v-model="form.down" title="Remove a machine when" word="below" :errors="errors" field="scale_down" />
              <p v-if="group.cost" class="text-[13px] text-muted-foreground">At {{ form.min }} to {{ form.max }} machines: {{ formatMoney(String((Number(group.cost.per_machine_hour) * (form.min || 0)).toFixed(4)), group.cost.currency) }} – {{ formatMoney(String((Number(group.cost.per_machine_hour) * (form.max || 0)).toFixed(4)), group.cost.currency) }} an hour.</p>
              <Button v-if="canManage" type="submit" class="self-start" :disabled="saving || !settled">Save</Button>
            </form>
          </section>

          <section v-else class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
            <SectionHeader title="Billing" hint="Hourly, before tax: each machine the group runs, while it runs." />
            <p v-if="!group.cost" class="text-sm text-muted-foreground">No price is shown for this group.</p>
            <dl v-else class="grid gap-3 text-sm sm:grid-cols-3">
              <div class="rounded-2xl bg-muted p-4"><dt class="text-[12px] text-muted-foreground">Per machine</dt><dd class="font-mono font-semibold">{{ formatMoney(group.cost.per_machine_hour, group.cost.currency) }}/h</dd></div>
              <div class="rounded-2xl bg-muted p-4"><dt class="text-[12px] text-muted-foreground">Now, {{ group.member_count }} machines</dt><dd class="font-mono font-semibold">{{ formatMoney(group.cost.per_hour, group.cost.currency) }}/h</dd>
                <dd class="text-[12px] text-muted-foreground">about {{ formatMoney(group.cost.per_month, group.cost.currency) }} a month</dd></div>
              <div class="rounded-2xl bg-muted p-4"><dt class="text-[12px] text-muted-foreground">Since last invoice</dt><dd class="font-mono font-semibold">{{ spent ? formatMoney(spent.amount.amount, spent.amount.currency) : '—' }}</dd></div>
            </dl>
            <p class="text-[13px] text-muted-foreground">Each machine is billed as a machine on {{ group.plan.name }}{{ group.boot_disk_gb ? ', with its disk,' : '' }} from when it joins until it is removed. The load balancer is billed as any load balancer.</p>
          </section>
        </main>
      </div>
    </template>

    <Dialog v-model:open="deleteOpen">
      <DialogContent class="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>Delete {{ group?.name }}?</DialogTitle>
          <DialogDescription>Its machines and load balancer are removed, and their charges stop.</DialogDescription>
        </DialogHeader>
        <NoticeBox>Its machines are destroyed with their disks. This can't be undone.</NoticeBox>
        <form class="flex flex-col gap-3" @submit.prevent="remove">
          <label for="confirm-group" class="text-sm">Type <span class="font-mono font-semibold">{{ group?.name }}</span> to confirm</label>
          <Input id="confirm-group" v-model="confirmName" class="h-10 font-mono" autocomplete="off" spellcheck="false" :aria-invalid="!!deleteError" />
          <p v-if="deleteError" class="text-sm font-medium text-destructive">{{ deleteError }}</p>
          <DialogFooter>
            <Button type="button" variant="outline" @click="deleteOpen = false">Cancel</Button>
            <Button type="submit" variant="destructive" :disabled="deleting || confirmName.trim() !== group?.name">Delete group</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  </div>
</template>
