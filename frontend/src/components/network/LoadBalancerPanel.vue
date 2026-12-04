<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { Plus, Trash2, X } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { errorMessage, fieldErrors } from '@/lib/api'
import { publicIpApi, type LoadBalancer, type PublicIp } from '@/lib/compute'

/** An extra IP's load balancers: one public port shared by machines of its network (docs/NETWORKING.md, N3). */
const props = defineProps<{ org: string; ip: PublicIp; machines: { id: string; name: string; private_ip: string | null; status: string }[]; canManage: boolean; queryKey: unknown[] }>()
const queryClient = useQueryClient()
const usable = computed(() => props.machines.filter((m) => ['running', 'stopped'].includes(m.status)))
const algorithms = { roundrobin: 'Round robin', leastconn: 'Least connections', source: 'Same client, same machine' } as const

const adding = ref(false)
const form = ref({ name: '', algorithm: 'roundrobin' as LoadBalancer['algorithm'], protocol: 'tcp' as 'tcp' | 'udp', publicPort: '', privatePort: '', machines: [] as string[] })
const errors = ref<Record<string, string>>({})
const saving = ref(false)
const refresh = () => queryClient.invalidateQueries({ queryKey: props.queryKey })

function toggle(id: string, on: boolean) {
  form.value.machines = on ? [...form.value.machines, id] : form.value.machines.filter((m) => m !== id)
}

async function add() {
  saving.value = true
  errors.value = {}
  try {
    await publicIpApi.addBalancer(props.org, props.ip.id, { name: form.value.name, algorithm: form.value.algorithm, protocol: form.value.protocol, public_port: Number(form.value.publicPort),
      private_port: form.value.privatePort ? Number(form.value.privatePort) : null, virtual_machine_ids: form.value.machines })
    toast.success('Load balancer added. Allow its public port in the firewall below for traffic to get through.')
    form.value = { name: '', algorithm: 'roundrobin', protocol: 'tcp', publicPort: '', privatePort: '', machines: [] }
    adding.value = false
    await refresh()
  } catch (e) {
    errors.value = fieldErrors(e) ?? {}
    if (!Object.keys(errors.value).length) toast.error(errorMessage(e))
  } finally {
    saving.value = false
  }
}

async function act(fn: () => Promise<unknown>, done: string) {
  try {
    await fn()
    toast.success(done)
    await refresh()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
const joining = ref<Record<string, string>>({})
const removing = ref<LoadBalancer | null>(null)
const memberText = { waiting: 'Waiting…', adding: 'Joining…', active: 'In rotation', removing: 'Leaving…', removed: 'Removed', failed: 'Failed' } as const
</script>

<template>
  <div class="flex flex-col gap-3">
    <div class="flex items-center gap-2">
      <h4 class="flex-1 text-sm font-semibold">Load balancers</h4>
      <Button v-if="canManage && ip.status === 'ready' && !adding" size="sm" variant="outline" class="bg-card shadow-none" @click="adding = true"><Plus class="size-4" aria-hidden="true" />Add load balancer</Button>
    </div>
    <p v-if="!ip.load_balancers.length && !adding" class="text-sm text-muted-foreground">None. A load balancer shares one public port between several machines.</p>

    <div v-for="lb in ip.load_balancers" :key="lb.id" class="flex flex-col gap-2 rounded-2xl border p-4 text-sm">
      <div class="flex flex-wrap items-center gap-3">
        <span class="font-mono font-semibold">{{ lb.name }}</span>
        <span class="font-mono text-muted-foreground">{{ lb.protocol.toUpperCase() }} {{ ip.address }}:{{ lb.public_port }} → :{{ lb.private_port }}</span>
        <span class="flex-1 text-muted-foreground">{{ algorithms[lb.algorithm] }}</span>
        <span :class="lb.status === 'failed' ? 'text-destructive' : lb.busy ? 'text-muted-foreground' : ''" :title="lb.failure_message ?? undefined">{{ lb.status === 'active' ? (lb.busy ? 'Updating…' : 'Active') : lb.status === 'adding' ? 'Adding…' : lb.status === 'deleting' ? 'Removing…' : 'Failed' }}</span>
        <Button v-if="canManage && lb.status === 'active' && !lb.busy" variant="ghost" size="icon" class="size-8 text-destructive hover:text-destructive" :aria-label="`Delete load balancer ${lb.name}`" @click="removing = lb">
          <Trash2 class="size-4" aria-hidden="true" />
        </Button>
      </div>
      <ul class="flex flex-wrap gap-2">
        <li v-for="m in lb.machines" :key="m.id" class="inline-flex items-center gap-1.5 rounded-full bg-muted px-2.5 py-1 text-[13px]" :title="m.failure_message ?? undefined">
          <span class="font-mono">{{ m.name }}</span><span class="text-muted-foreground">{{ memberText[m.status] }}</span>
          <button v-if="canManage && m.status === 'active' && lb.machines.filter((x) => x.status === 'active').length > 1" type="button" class="rounded-full p-0.5 hover:bg-background" :aria-label="`Take ${m.name} out`"
            @click="act(() => publicIpApi.removeBalanced(org, lb.id, m.id), `${m.name} is leaving the rotation.`)"><X class="size-3.5" aria-hidden="true" /></button>
        </li>
      </ul>
      <div v-if="canManage && lb.status === 'active' && usable.some((u) => !lb.machines.some((m) => m.id === u.id))" class="flex flex-wrap items-center gap-2">
        <Select v-model="joining[lb.id]">
          <SelectTrigger class="h-9 w-64" :aria-label="`Machine to add to ${lb.name}`"><SelectValue placeholder="Add a machine" /></SelectTrigger>
          <SelectContent><SelectItem v-for="u in usable.filter((u) => !lb.machines.some((m) => m.id === u.id))" :key="u.id" :value="u.id">{{ u.name }} ({{ u.private_ip }})</SelectItem></SelectContent>
        </Select>
        <Button size="sm" variant="outline" class="bg-card shadow-none" :disabled="!joining[lb.id]" @click="act(() => publicIpApi.addBalanced(org, lb.id, joining[lb.id]!), 'The machine is joining the rotation.'); joining[lb.id] = ''">Add</Button>
      </div>
    </div>

    <form v-if="adding" class="flex flex-col gap-4 rounded-2xl border p-4" @submit.prevent="add">
      <div class="grid gap-4 sm:grid-cols-[1fr_110px_120px_120px]">
        <FormField id="lb-name" label="Name" :error="errors.name"><Input id="lb-name" v-model="form.name" class="h-10 font-mono" placeholder="web" spellcheck="false" /></FormField>
        <FormField id="lb-protocol" label="Protocol" :error="errors.protocol">
          <Select v-model="form.protocol"><SelectTrigger id="lb-protocol" class="h-10"><SelectValue /></SelectTrigger>
            <SelectContent><SelectItem value="tcp">TCP</SelectItem><SelectItem value="udp">UDP</SelectItem></SelectContent></Select>
        </FormField>
        <FormField id="lb-public" label="Public port" :error="errors.public_port"><Input id="lb-public" v-model="form.publicPort" class="h-10 font-mono" inputmode="numeric" placeholder="80" /></FormField>
        <FormField id="lb-private" label="Machine port" :error="errors.private_port" optional><Input id="lb-private" v-model="form.privatePort" class="h-10 font-mono" inputmode="numeric" :placeholder="form.publicPort || '80'" /></FormField>
      </div>
      <FormField id="lb-algorithm" label="How it shares traffic" :error="errors.algorithm">
        <Select v-model="form.algorithm"><SelectTrigger id="lb-algorithm" class="h-10"><SelectValue /></SelectTrigger>
          <SelectContent><SelectItem v-for="(label, k) in algorithms" :key="k" :value="k">{{ label }}</SelectItem></SelectContent></Select>
      </FormField>
      <fieldset class="flex flex-col gap-2">
        <legend class="mb-1 text-sm font-medium">Machines</legend>
        <label v-for="m in usable" :key="m.id" class="flex items-center gap-2 text-sm">
          <Checkbox :model-value="form.machines.includes(m.id)" @update:model-value="(v) => toggle(m.id, v === true)" /><span class="font-mono">{{ m.name }}</span><span class="text-muted-foreground">{{ m.private_ip }}</span>
        </label>
        <p v-if="!usable.length" class="text-sm text-muted-foreground">No machines on this network yet.</p>
        <p v-if="errors.virtual_machine_ids" class="text-sm text-destructive">{{ errors.virtual_machine_ids }}</p>
      </fieldset>
      <div class="flex gap-2">
        <Button type="submit" :disabled="saving || !form.name || !form.publicPort || !form.machines.length">Add load balancer</Button>
        <Button type="button" variant="ghost" @click="adding = false; errors = {}">Cancel</Button>
      </div>
    </form>

    <ConfirmDialog :open="removing !== null" :title="removing ? `Delete load balancer ${removing.name}?` : ''"
      :description="removing ? `Traffic to ${ip.address}:${removing.public_port} stops reaching its machines. The machines keep running.` : ''"
      confirm="Delete load balancer" destructive @update:open="(o: boolean) => { if (!o) removing = null }" @confirmed="removing && act(() => publicIpApi.deleteBalancer(org, removing!.id), 'Load balancer is being removed.')" />
  </div>
</template>
