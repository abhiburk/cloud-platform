<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Plus, ShieldCheck, Trash2 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { errorMessage, fieldErrors } from '@/lib/api'
import { publicIpApi, type FirewallRule } from '@/lib/compute'

/** A public IP's inbound firewall: everything is refused unless a rule here allows it (docs/NETWORKING.md, N2). */
const props = defineProps<{ org: string; publicIpId: string; canManage: boolean }>()
const queryClient = useQueryClient()
const key = computed(() => ['public-ip', props.org, props.publicIpId])
const { data: ip } = useQuery({
  queryKey: key, queryFn: () => publicIpApi.show(props.org, props.publicIpId),
  refetchInterval: (q) => (q.state.data?.busy || q.state.data?.firewall_rules.some((r) => r.busy) ? 4000 : false),
})
const rules = computed(() => ip.value?.firewall_rules ?? [])

const presets = [
  { label: 'SSH', protocol: 'tcp', ports: '22' }, { label: 'RDP', protocol: 'tcp', ports: '3389' },
  { label: 'HTTP', protocol: 'tcp', ports: '80' }, { label: 'HTTPS', protocol: 'tcp', ports: '443' }, { label: 'Ping', protocol: 'icmp', ports: '' },
] as const
const adding = ref(false)
const form = ref({ protocol: 'tcp' as FirewallRule['protocol'], ports: '', sources: '' })
const errors = ref<Record<string, string>>({})
const saving = ref(false)

function use(p: (typeof presets)[number]) {
  adding.value = true
  form.value = { ...form.value, protocol: p.protocol, ports: p.ports }
}

async function add() {
  const [start, end] = form.value.ports.split('-').map((x) => x.trim())
  const cidrs = form.value.sources.split(/[\s,]+/).filter(Boolean)
  saving.value = true
  errors.value = {}
  try {
    await publicIpApi.addRule(props.org, props.publicIpId, {
      protocol: form.value.protocol, ...(form.value.protocol === 'icmp' ? {} : { start_port: start ? Number(start) : null, end_port: end ? Number(end) : null }),
      ...(cidrs.length ? { cidrs } : {}),
    })
    toast.success('Rule added. It takes effect in a few seconds.')
    form.value = { protocol: 'tcp', ports: '', sources: '' }
    adding.value = false
    await queryClient.invalidateQueries({ queryKey: key.value })
  } catch (e) {
    errors.value = fieldErrors(e) ?? {}
    if (!Object.keys(errors.value).length) toast.error(errorMessage(e))
  } finally {
    saving.value = false
  }
}

const removing = ref<FirewallRule | null>(null)
async function remove() {
  const rule = removing.value
  if (!rule) return
  try {
    await publicIpApi.deleteRule(props.org, rule.id)
    toast.success('Rule removed. Traffic it allowed is refused in a few seconds.')
    await queryClient.invalidateQueries({ queryKey: key.value })
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

const ports = (r: FirewallRule) => (r.protocol === 'icmp' ? 'All' : r.start_port === r.end_port ? String(r.start_port) : `${r.start_port}–${r.end_port}`)
const from = (r: FirewallRule) => (r.cidrs.length === 1 && r.cidrs[0] === '0.0.0.0/0' ? 'Anywhere' : r.cidrs.join(', '))
const statusText: Record<FirewallRule['status'], string> = { adding: 'Adding…', active: 'Active', deleting: 'Removing…', deleted: 'Removed', failed: 'Failed' }
</script>

<template>
  <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
    <SectionHeader title="Firewall" :hint="`Inbound traffic to ${ip?.address ?? 'its public IP'} is refused unless a rule allows it. Outbound traffic is allowed.`">
      <Button v-if="canManage && ip?.status === 'ready' && !adding" size="sm" variant="outline" class="bg-card shadow-none" @click="adding = true"><Plus class="size-4" aria-hidden="true" />Add rule</Button>
    </SectionHeader>
    <p v-if="ip?.status === 'acquiring'" class="text-sm text-muted-foreground">Its public IP is being set up. Rules can be added once it's ready.</p>
    <p v-else-if="ip?.status === 'failed'" class="text-sm text-destructive">The public IP couldn't be set up: {{ ip.failure_message }}</p>

    <div v-if="rules.length" class="overflow-x-auto">
      <table class="w-full min-w-[520px] text-sm">
        <thead><tr class="text-left text-[12px] text-muted-foreground"><th class="py-2 font-semibold">Protocol</th><th class="font-semibold">Ports</th><th class="font-semibold">From</th><th class="font-semibold">Status</th><th><span class="sr-only">Actions</span></th></tr></thead>
        <tbody>
          <tr v-for="r in rules" :key="r.id" class="border-t">
            <td class="py-2.5 font-mono uppercase">{{ r.protocol }}</td>
            <td class="font-mono">{{ ports(r) }}</td>
            <td class="font-mono">{{ from(r) }}</td>
            <td :class="r.status === 'failed' ? 'text-destructive' : r.busy ? 'text-muted-foreground' : ''" :title="r.failure_message ?? undefined">{{ statusText[r.status] }}</td>
            <td class="text-right">
              <Button v-if="canManage && r.status === 'active'" variant="ghost" size="icon" class="size-8 text-destructive hover:text-destructive" :aria-label="`Remove rule ${r.protocol} ${ports(r)}`" @click="removing = r">
                <Trash2 class="size-4" aria-hidden="true" />
              </Button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <p v-else-if="ip?.status === 'ready'" class="flex items-center gap-2 text-sm text-muted-foreground"><ShieldCheck class="size-4" aria-hidden="true" />No rules: nothing can reach this machine from the internet.</p>

    <form v-if="adding" class="flex flex-col gap-4 rounded-2xl border p-4" @submit.prevent="add">
      <div class="flex flex-wrap gap-2" aria-label="Common rules">
        <Button v-for="p in presets" :key="p.label" type="button" size="sm" variant="outline" class="h-8 rounded-full bg-card shadow-none" @click="use(p)">{{ p.label }}</Button>
      </div>
      <div class="grid gap-4 sm:grid-cols-[140px_160px_1fr]">
        <FormField id="fw-protocol" label="Protocol" :error="errors.protocol">
          <Select v-model="form.protocol">
            <SelectTrigger id="fw-protocol" class="h-10"><SelectValue /></SelectTrigger>
            <SelectContent><SelectItem value="tcp">TCP</SelectItem><SelectItem value="udp">UDP</SelectItem><SelectItem value="icmp">ICMP (ping)</SelectItem></SelectContent>
          </Select>
        </FormField>
        <FormField id="fw-ports" label="Ports" :error="errors.start_port ?? errors.end_port" :hint="form.protocol === 'icmp' ? 'ICMP has no ports.' : 'One port, or a range like 8000-8100.'">
          <Input id="fw-ports" v-model="form.ports" class="h-10 font-mono" :disabled="form.protocol === 'icmp'" inputmode="numeric" placeholder="22" />
        </FormField>
        <FormField id="fw-sources" label="From" :error="errors.cidrs ?? Object.entries(errors).find(([k]) => k.startsWith('cidrs.'))?.[1]" hint="IPv4 addresses or ranges, separated by commas. Empty: anywhere." optional>
          <Input id="fw-sources" v-model="form.sources" class="h-10 font-mono" spellcheck="false" placeholder="203.0.113.0/24" />
        </FormField>
      </div>
      <div class="flex gap-2">
        <Button type="submit" :disabled="saving">Add rule</Button>
        <Button type="button" variant="ghost" @click="adding = false; errors = {}">Cancel</Button>
      </div>
    </form>

    <ConfirmDialog
      :open="removing !== null"
      :title="removing ? `Remove the ${removing.protocol.toUpperCase()} ${ports(removing)} rule?` : ''"
      :description="removing ? `Traffic it allows from ${from(removing).toLowerCase() === 'anywhere' ? 'anywhere' : from(removing)} is refused once it's removed.` : ''"
      confirm="Remove rule"
      destructive
      @update:open="(o: boolean) => { if (!o) removing = null }"
      @confirmed="remove"
    />
  </section>
</template>
