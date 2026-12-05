<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Boxes, Copy, Download, SquareTerminal } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { useRoute } from 'vue-router'
import { toast } from 'vue-sonner'

import ClusterActions from '@/components/kubernetes/ClusterActions.vue'
import StatusBadge from '@/components/compute/StatusBadge.vue'
import DetailHeader from '@/components/layout/DetailHeader.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import SectionTabs from '@/components/layout/SectionTabs.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { memory } from '@/lib/compute'
import { dateTimeShort, dateTimeText } from '@/lib/dates'
import { actionLabel, kubectlDownloads, kubernetesApi, roleLabel, type ClusterNode } from '@/lib/kubernetes'
import { formatMoney } from '@/lib/onboarding'
import { startTask } from '@/lib/tasks'
import { useAuth } from '@/stores/auth'

/**
 * One cluster, with CloudStack's tabs (docs/KUBERNETES.md): Overview, Access (kubeconfig, kubectl), Instances (its
 * node VMs), Firewall, Port forwarding and Load balancing (the rules on its IP, read only), Activity. Polls while busy.
 */
const auth = useAuth()
const route = useRoute()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
const id = computed(() => String(route.params.cluster))
const { data: cluster, error } = useQuery({
  queryKey: computed(() => ['kubernetes-cluster', org.value, id.value]),
  queryFn: () => kubernetesApi.cluster(org.value, id.value),
  refetchInterval: (q) => (q.state.data?.busy || q.state.data?.status === 'provisioning' ? 3000 : false),
})
const tabs = [{ key: 'overview', label: 'Overview' }, { key: 'access', label: 'Access' }, { key: 'instances', label: 'Instances' }, { key: 'firewall', label: 'Firewall' },
  { key: 'port-forwarding', label: 'Port forwarding' }, { key: 'load-balancing', label: 'Load balancing' }, { key: 'activity', label: 'Activity' }] as const
const tab = computed(() => tabs.find((t) => t.key === route.params.tab)?.key ?? 'overview')
const canManage = computed(() => auth.can('resources.manage'))
const live = computed(() => !!cluster.value && !['deleted', 'failed'].includes(cluster.value.status))

// The rules on its IP: for the rule tabs, and the SSH port of each node.
const { data: rules } = useQuery({
  queryKey: computed(() => ['kubernetes-rules', org.value, id.value]),
  queryFn: () => kubernetesApi.rules(org.value, id.value),
  enabled: computed(() => live.value && !!cluster.value?.public_ip && ['instances', 'firewall', 'port-forwarding', 'load-balancing', 'access'].includes(tab.value)),
})
const sshPort = (n: ClusterNode) => rules.value?.port_forwarding.find((r) => r.virtual_machine_name === n.name && r.private_start === 22)?.public_start ?? null

// What it costs now, at its current size (CloudBill's prices for this account).
const { data: cost } = useQuery({
  queryKey: computed(() => ['kubernetes-cost', org.value, id.value, cluster.value?.plan.id, cluster.value?.workers, cluster.value?.ha]),
  queryFn: () => kubernetesApi.estimate(org.value, { region_id: cluster.value!.region.id, size_id: cluster.value!.plan.id, workers: cluster.value!.workers, ha: cluster.value!.ha, node_disk_gb: cluster.value!.node_disk_gb ?? null }),
  enabled: computed(() => live.value),
  retry: false,
})

// Instances: a chosen worker can be removed (the cluster scales down by it).
const removing = ref<ClusterNode | null>(null)
const removeOpen = computed({ get: () => removing.value !== null, set: (v) => { if (!v) removing.value = null } })
const canRemove = computed(() => canManage.value && cluster.value?.status === 'running' && !cluster.value.busy && !cluster.value.autoscaling && cluster.value.workers > 1)
async function removeNode(): Promise<void> {
  const node = removing.value
  if (!node) return
  try {
    const next = await kubernetesApi.scale(org.value, id.value, { remove_node_ids: [node.id] })
    queries.setQueryData(['kubernetes-cluster', org.value, id.value], { ...cluster.value, ...next })
    startTask(`Removing node ${node.name}`)
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

async function copy(text: string): Promise<void> {
  await navigator.clipboard.writeText(text)
  toast.success('Copied')
}
async function kubeconfig(): Promise<void> {
  try {
    await kubernetesApi.downloadKubeconfig(org.value, id.value, cluster.value!.name)
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
// Access: kubectl of the cluster's version, and the commands to try it.
const kubectlVersion = computed(() => cluster.value?.version.semantic_version ?? cluster.value?.version.name ?? '')
const downloads = computed(() => (kubectlVersion.value ? kubectlDownloads(kubectlVersion.value) : []))
const commands = computed(() => `export KUBECONFIG=~/Downloads/${cluster.value?.name}.kubeconfig
kubectl version
kubectl get nodes
kubectl get pods --all-namespaces`)
// A node's console: a short-lived URL asked for at the click (the tab opens first, or the browser blocks it).
async function openConsole(n: ClusterNode): Promise<void> {
  const win = window.open('about:blank', '_blank')
  try {
    const url = await kubernetesApi.nodeConsole(org.value, id.value, n.id)
    if (win) {
      win.opener = null
      win.location.href = url
    } else window.location.href = url
  } catch (e) {
    win?.close()
    toast.error(errorMessage(e))
  }
}
const ports = (a: number | null, b: number | null) => (a === null ? 'all' : a === b || b === null ? String(a) : `${a}–${b}`)
</script>

<template>
  <div class="flex flex-col gap-6">
    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!cluster" class="h-64 rounded-[22px]" />

    <template v-else>
      <DetailHeader :title="cluster.name" mono>
        <template #icon><Boxes aria-hidden="true" /></template>
        <template #badges><StatusBadge :status="cluster.status" :busy="cluster.busy" /></template>
        Kubernetes {{ cluster.version.name }} · {{ cluster.region.name }} · {{ cluster.control_nodes + cluster.workers }} nodes{{ cluster.ha ? ' · HA' : '' }}
        <template v-if="canManage" #actions><ClusterActions :org="org" :cluster="cluster" variant="buttons" /></template>
      </DetailHeader>
      <Alert v-if="cluster.failure_message" variant="destructive"><AlertDescription>{{ cluster.failure_message }}</AlertDescription></Alert>

      <SectionTabs :model-value="tab" label="Cluster sections"
        :options="tabs.map((t) => ({ value: t.key, label: t.label, count: t.key === 'instances' ? String(cluster!.nodes?.length ?? 0) : null, to: { name: 'kubernetes.show', params: { cluster: cluster!.id, tab: t.key === 'overview' ? undefined : t.key } } }))" />

      <div v-if="tab === 'overview'" class="grid gap-4 lg:grid-cols-3">
        <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6 lg:col-span-2">
          <SectionHeader title="Details" />
          <dl class="grid grid-cols-[150px_1fr] gap-x-3 gap-y-2 text-sm">
            <dt class="text-muted-foreground">Version</dt><dd class="font-mono">{{ cluster.version.name }}</dd>
            <dt class="text-muted-foreground">API endpoint</dt><dd class="font-mono">{{ cluster.endpoint ?? '—' }}</dd>
            <dt class="text-muted-foreground">Public IP</dt><dd><span class="font-mono">{{ cluster.public_ip ?? '—' }}</span><span v-if="cluster.public_ip" class="block text-[12px] text-muted-foreground">Made for the cluster (API and SSH to the nodes); released when it is deleted.</span></dd>
            <dt class="text-muted-foreground">Control plane</dt><dd>{{ cluster.control_nodes }} node{{ cluster.control_nodes === 1 ? '' : 's' }}{{ cluster.ha ? ' (high availability)' : '' }}</dd>
            <dt class="text-muted-foreground">Workers</dt><dd>{{ cluster.workers }}<template v-if="cluster.autoscaling"> · autoscaling {{ cluster.autoscaling.min }}–{{ cluster.autoscaling.max }}</template></dd>
            <dt class="text-muted-foreground">Node plan</dt><dd>{{ cluster.plan.name }}<span v-if="cluster.plan.cpu" class="font-mono text-muted-foreground"> · {{ cluster.plan.cpu }} vCPU · {{ memory(cluster.plan.memory_mb ?? 0) }}{{ cluster.node_disk_gb ? ` · ${cluster.node_disk_gb} GB disk` : '' }}</span></dd>
            <dt class="text-muted-foreground">SSH key</dt><dd>{{ cluster.ssh_key ?? 'None' }}</dd>
            <dt class="text-muted-foreground">Created</dt><dd :title="dateTimeText(cluster.created_at)">{{ dateTimeShort(cluster.created_at) }}<template v-if="cluster.ready_at"> · running since {{ dateTimeShort(cluster.ready_at) }}</template></dd>
          </dl>
        </section>
        <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Billing" hint="Hourly, before tax." />
          <p v-if="cost"><span class="font-mono text-2xl font-bold">{{ formatMoney(cost.per_month, cost.currency) }}</span><span class="text-muted-foreground"> a month</span></p>
          <p v-if="cost" class="font-mono text-[13px] text-muted-foreground">{{ formatMoney(cost.per_hour, cost.currency) }} an hour at {{ cost.nodes }} nodes</p>
          <p class="text-[13px] text-muted-foreground">The cluster, each node as a machine, their disks and the public IP. Nodes added or removed by scaling are billed only while they run; a stopped cluster stays billed.</p>
        </section>
      </div>

      <div v-else-if="tab === 'access'" class="flex flex-col gap-4">
        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Using the command line" hint="kubectl, the Kubernetes command-line tool, with the cluster's kubeconfig." />
          <ol class="flex flex-col gap-5">
            <li class="flex gap-4">
              <span class="flex size-7 shrink-0 items-center justify-center rounded-full bg-secondary text-[13px] font-bold text-primary">1</span>
              <div class="flex min-w-0 flex-1 flex-col gap-2">
                <p class="font-semibold">Download the kubeconfig</p>
                <p class="text-[13px] text-muted-foreground">It holds the cluster's address and admin credentials: keep it private, like a password.</p>
                <Button class="self-start" :disabled="cluster.status !== 'running'" @click="kubeconfig"><Download class="size-4" aria-hidden="true" />Download {{ cluster.name }}.kubeconfig</Button>
                <p v-if="cluster.status !== 'running'" class="text-[13px] text-muted-foreground">Available while the cluster runs.</p>
              </div>
            </li>
            <li class="flex gap-4">
              <span class="flex size-7 shrink-0 items-center justify-center rounded-full bg-secondary text-[13px] font-bold text-primary">2</span>
              <div class="flex min-w-0 flex-1 flex-col gap-2">
                <p class="font-semibold">Download kubectl {{ kubectlVersion }}</p>
                <p class="text-[13px] text-muted-foreground">The same version as the cluster (one minor version either side also works). On Linux and macOS, make it executable: <code class="font-mono">chmod +x kubectl</code>.</p>
                <div class="flex flex-wrap gap-2">
                  <Button v-for="d in downloads" :key="d.url" as-child variant="outline" size="sm"><a :href="d.url" rel="noopener noreferrer" target="_blank">{{ d.label }}<span class="text-muted-foreground">{{ d.note }}</span></a></Button>
                </div>
              </div>
            </li>
            <li class="flex gap-4">
              <span class="flex size-7 shrink-0 items-center justify-center rounded-full bg-secondary text-[13px] font-bold text-primary">3</span>
              <div class="flex min-w-0 flex-1 flex-col gap-2">
                <p class="font-semibold">Use kubectl with the kubeconfig</p>
                <div class="relative">
                  <pre class="overflow-x-auto rounded-xl bg-muted p-4 pr-12 font-mono text-[13px]">{{ commands }}</pre>
                  <button type="button" class="absolute top-3 right-3 text-muted-foreground hover:text-foreground" aria-label="Copy the commands" @click="copy(commands)"><Copy class="size-4" aria-hidden="true" /></button>
                </div>
                <p class="text-[13px] text-muted-foreground">On Windows (PowerShell): <code class="font-mono">$env:KUBECONFIG="$HOME\Downloads\{{ cluster.name }}.kubeconfig"</code>, then the same kubectl commands.</p>
              </div>
            </li>
          </ol>
        </section>
        <div class="grid gap-4 lg:grid-cols-2">
          <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
            <SectionHeader title="Kubernetes dashboard" hint="The web UI, reached through kubectl on your computer." />
            <pre class="overflow-x-auto rounded-xl bg-muted p-4 font-mono text-[13px]">kubectl --kubeconfig {{ cluster.name }}.kubeconfig proxy</pre>
            <p class="text-[13px] break-all text-muted-foreground">Then open <code class="font-mono">http://localhost:8001/api/v1/namespaces/kubernetes-dashboard/services/https:kubernetes-dashboard:/proxy/</code> and sign in with a token: <code class="font-mono">kubectl -n kubernetes-dashboard create token kubernetes-dashboard</code>.</p>
          </section>
          <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
            <SectionHeader title="SSH to the nodes" :hint="cluster.ssh_key ? `As user cloud with your key ${cluster.ssh_key}, through the cluster's IP.` : 'No SSH key was chosen when the cluster was created: use a node\'s Console on the Instances tab.'" />
            <ul v-if="cluster.ssh_key && cluster.public_ip" class="flex flex-col gap-1.5 font-mono text-[13px]">
              <li v-for="n in cluster.nodes ?? []" :key="n.id" class="flex items-center gap-2">
                <span>ssh -p {{ sshPort(n) ?? '…' }} cloud@{{ cluster.public_ip }}</span><span class="font-sans text-muted-foreground">({{ n.name }})</span>
                <button v-if="sshPort(n)" type="button" class="text-muted-foreground hover:text-foreground" :aria-label="`Copy the SSH command for ${n.name}`" @click="copy(`ssh -p ${sshPort(n)} cloud@${cluster.public_ip}`)"><Copy class="size-3.5" aria-hidden="true" /></button>
              </li>
            </ul>
          </section>
        </div>
      </div>

      <section v-else-if="tab === 'instances'" class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
        <SectionHeader title="Nodes" hint="The cluster's virtual machines, made and deleted with it: scale the cluster to add or remove them. Billed as machines while they run." />
        <p v-if="!cluster.nodes?.length" class="text-sm text-muted-foreground">No nodes yet: they appear as the cluster is created.</p>
        <div v-else class="overflow-x-auto">
          <table class="list-table min-w-[860px]">
            <thead><tr><th>Node</th><th>Role</th><th>State</th><th>Disk</th><th>Private IP</th><th>SSH</th><th><span class="sr-only">Actions</span></th></tr></thead>
            <tbody>
              <tr v-for="n in cluster.nodes" :key="n.id">
                <td class="font-mono font-semibold">{{ n.name }}<span class="sub font-sans">{{ cluster.plan.name }}<template v-if="cluster.plan.cpu"> · {{ cluster.plan.cpu }} vCPU · {{ memory(cluster.plan.memory_mb ?? 0) }}</template></span></td>
                <td>{{ roleLabel[n.role] ?? n.role }}</td>
                <td><StatusBadge :status="n.state.toLowerCase()" /></td>
                <td class="whitespace-nowrap">{{ n.disk_gb ? `${n.disk_gb} GB` : '—' }}<span class="sub">root disk</span></td>
                <td class="font-mono">{{ n.private_ip ?? '—' }}</td>
                <td class="font-mono">{{ sshPort(n) && cluster.public_ip ? `${cluster.public_ip}:${sshPort(n)}` : '—' }}</td>
                <td class="text-right whitespace-nowrap">
                  <Button v-if="canManage" variant="ghost" size="sm" :disabled="cluster.status !== 'running' || n.state !== 'Running'" @click="openConsole(n)"><SquareTerminal class="size-4" aria-hidden="true" />Console</Button>
                  <Button v-if="n.role === 'worker' && canRemove" variant="ghost" size="sm" class="text-destructive" @click="removing = n">Remove</Button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <section v-else-if="tab === 'firewall'" class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
        <SectionHeader title="Firewall" :hint="`Inbound traffic allowed to ${cluster.public_ip ?? 'the cluster\'s IP'}. CloudStack keeps these rules for the cluster.`" />
        <p v-if="!rules?.firewall.length" class="text-sm text-muted-foreground">{{ rules ? 'No rules.' : cluster.public_ip ? 'Loading…' : 'The cluster has no public IP yet.' }}</p>
        <table v-else class="list-table"><thead><tr><th>Protocol</th><th>Ports</th><th>From</th></tr></thead>
          <tbody><tr v-for="(r, i) in rules.firewall" :key="i"><td class="uppercase">{{ r.protocol }}</td><td class="font-mono">{{ ports(r.start_port, r.end_port) }}</td><td class="font-mono">{{ r.cidrs }}</td></tr></tbody></table>
      </section>

      <section v-else-if="tab === 'port-forwarding'" class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
        <SectionHeader title="Port forwarding" hint="Ports on the cluster's IP sent to a node: SSH to each node." />
        <p v-if="!rules?.port_forwarding.length" class="text-sm text-muted-foreground">{{ rules ? 'No rules.' : cluster.public_ip ? 'Loading…' : 'The cluster has no public IP yet.' }}</p>
        <table v-else class="list-table"><thead><tr><th>Public port</th><th>Node</th><th>Private port</th><th>Protocol</th></tr></thead>
          <tbody><tr v-for="(r, i) in rules.port_forwarding" :key="i"><td class="font-mono">{{ ports(r.public_start, r.public_end) }}</td><td class="font-mono">{{ r.virtual_machine_name ?? '—' }}</td>
            <td class="font-mono">{{ ports(r.private_start, r.private_end) }}</td><td class="uppercase">{{ r.protocol }}</td></tr></tbody></table>
      </section>

      <section v-else-if="tab === 'load-balancing'" class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
        <SectionHeader title="Load balancing" hint="With high availability, the API is balanced across the control-plane nodes." />
        <p v-if="!rules?.load_balancing.length" class="text-sm text-muted-foreground">{{ rules ? (cluster.ha ? 'No rules.' : 'None: a cluster without high availability has one control-plane node.') : cluster.public_ip ? 'Loading…' : 'The cluster has no public IP yet.' }}</p>
        <table v-else class="list-table"><thead><tr><th>Name</th><th>Ports</th><th>Algorithm</th><th>Nodes</th></tr></thead>
          <tbody><tr v-for="(r, i) in rules.load_balancing" :key="i"><td class="font-mono">{{ r.name }}</td><td class="font-mono">{{ r.public_port }} → {{ r.private_port }} {{ r.protocol.toUpperCase() }}</td>
            <td>{{ r.algorithm }}</td><td class="font-mono text-[13px]">{{ r.nodes.join(', ') }}</td></tr></tbody></table>
      </section>

      <section v-else class="flex flex-col gap-2 rounded-[22px] border bg-card p-6">
        <SectionHeader title="Activity" hint="What was done to the cluster, and how it went." />
        <p v-if="!cluster.events?.length" class="text-sm text-muted-foreground">Nothing yet.</p>
        <ul class="divide-y">
          <li v-for="(e, i) in cluster.events" :key="i" class="flex flex-wrap items-center gap-3 py-2.5 text-sm">
            <span class="w-40 text-muted-foreground" :title="dateTimeText(e.at)">{{ dateTimeShort(e.at) }}</span>
            <span class="flex-1">{{ e.outcome === 'requested' ? `${actionLabel[e.action] ?? e.action} — requested` : e.outcome === 'failed' ? `${actionLabel[e.action] ?? e.action} — failed` : actionLabel[e.action] ?? e.action }}
              <span v-if="e.message" class="block text-[13px] text-destructive">{{ e.message }}</span></span>
          </li>
        </ul>
      </section>
    </template>
    <ConfirmDialog v-model:open="removeOpen" :title="`Remove ${removing?.name}?`" confirm="Remove node" destructive
      description="The cluster scales down by this worker: its pods move to the other workers, and it stops being billed once it is gone." @confirmed="removeNode" />
  </div>
</template>
