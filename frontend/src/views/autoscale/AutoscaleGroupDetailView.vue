<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Layers, MoreHorizontal, Pause, Play, Terminal, Trash2 } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { toast } from 'vue-sonner'

import PoliciesEditor from '@/components/autoscale/PoliciesEditor.vue'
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
import { autoscaleApi, conditionText, type GroupMember, type Policy } from '@/lib/autoscale'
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

// Rules: size, polling interval and policies, saved together. The counters are the network's (from the options).
const { data: options } = useQuery({ queryKey: computed(() => ['autoscale-options', org.value]), queryFn: () => autoscaleApi.options(org.value), staleTime: 60_000, enabled: computed(() => tab.value === 'rules') })
const counters = computed(() => options.value?.networks.find((n) => n.id === group.value?.network.id)?.counters ?? [])
const form = ref({ min: 1, max: 1, interval: 30 })
const policies = ref<Policy[]>([])
watch(() => group.value?.id, () => {
  const g = group.value
  if (g) {
    form.value = { min: g.min_members, max: g.max_members, interval: g.interval_seconds }
    policies.value = JSON.parse(JSON.stringify(g.policies)) as Policy[]
  }
}, { immediate: true })
const errors = ref<FieldErrors>({})
const saving = ref(false)
async function save(): Promise<void> {
  saving.value = true
  errors.value = {}
  try {
    const f = form.value
    queries.setQueryData(['autoscale-group', org.value, id.value], await autoscaleApi.update(org.value, id.value, { min_members: f.min, max_members: f.max, interval_seconds: f.interval, policies: policies.value }))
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
                <div v-if="group.ssh_key_names"><dt class="text-[12px] text-muted-foreground">SSH keys</dt><dd class="font-medium">{{ group.ssh_key_names }}</dd></div>
                <div class="grid grid-cols-2 gap-3">
                  <div><dt class="text-[12px] text-muted-foreground">Polling</dt><dd class="font-medium">every {{ group.interval_seconds }} s</dd></div>
                  <div><dt class="text-[12px] text-muted-foreground">Expunge grace</dt><dd class="font-medium">{{ group.expunge_grace_seconds }} s</dd></div>
                </div>
                <div v-if="group.has_user_data"><dt class="text-[12px] text-muted-foreground">User data</dt><dd class="font-medium">Given at first boot</dd></div>
                <div v-for="p in group.policies" :key="p.name + p.action"><dt class="text-[12px] text-muted-foreground">{{ p.action === 'ScaleUp' ? 'Scale up' : 'Scale down' }} · {{ p.name }}</dt>
                  <dd class="font-medium">{{ p.conditions.map((c) => conditionText(c)).join(' and ') }} for {{ p.duration_seconds }} s</dd></div>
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
            <SectionHeader title="Size and policies" hint="Saved together: the cloud's policies are replaced, the group paused for a moment while they are." />
            <form class="flex flex-col gap-5" @submit.prevent="save">
              <div class="grid max-w-xl grid-cols-1 gap-3 sm:grid-cols-3">
                <FormField id="rules-min" label="Min members" :error="errors.min_members" tooltip="The minimum number of members in the group: the number of instances will be equal to or more than this number.">
                  <Input id="rules-min" v-model.number="form.min" type="number" min="1" max="10" class="h-10" :disabled="!canManage || !settled" /></FormField>
                <FormField id="rules-max" label="Max members" :error="errors.max_members" tooltip="The maximum number of members in the group: the number of instances will be equal to or less than this number.">
                  <Input id="rules-max" v-model.number="form.max" type="number" min="1" max="10" class="h-10" :disabled="!canManage || !settled" /></FormField>
                <FormField id="rules-interval" label="Polling interval (sec)" :error="errors.interval_seconds" tooltip="The frequency in which the performance counters are collected.">
                  <Input id="rules-interval" v-model.number="form.interval" type="number" min="5" max="3600" class="h-10" :disabled="!canManage || !settled" /></FormField>
              </div>
              <div class="flex flex-col gap-2"><h3 class="font-semibold">Scale-up policies</h3>
                <PoliciesEditor v-model="policies" action="ScaleUp" :counters="counters" :errors="errors" :disabled="!canManage || !settled" /></div>
              <div class="flex flex-col gap-2"><h3 class="font-semibold">Scale-down policies</h3>
                <PoliciesEditor v-model="policies" action="ScaleDown" :counters="counters" :errors="errors" :disabled="!canManage || !settled" /></div>
              <p v-if="errors.policies" class="text-sm font-medium text-destructive">{{ errors.policies }}</p>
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
