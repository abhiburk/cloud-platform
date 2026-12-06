<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Boxes, Copy, Download, SquareTerminal, Trash2 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { toast } from 'vue-sonner'

import CountryFlag from '@/components/catalog/CountryFlag.vue'
import CopyButton from '@/components/compute/CopyButton.vue'
import StatusBadge from '@/components/compute/StatusBadge.vue'
import ClusterActions from '@/components/kubernetes/ClusterActions.vue'
import RefreshButton from '@/components/layout/RefreshButton.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import SectionTabs from '@/components/layout/SectionTabs.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { useSpend } from '@/lib/billing'
import { memory } from '@/lib/compute'
import { dateTimeShort, dateTimeText } from '@/lib/dates'
import { actionLabel, costPartLabel, kubectlDownloads, kubernetesApi, roleLabel, type ClusterNode } from '@/lib/kubernetes'
import { addAmounts, multiplyAmount } from '@/lib/money'
import { formatMoney } from '@/lib/onboarding'
import { startTask } from '@/lib/tasks'
import { useAuth } from '@/stores/auth'

/**
 * One cluster, laid out as a machine's page (docs/KUBERNETES.md): a toolbar, a side panel (connect, details, cost)
 * the same on every tab, and CloudStack's tabs: Instances, Access, Billing, Firewall, Port forwarding, Load
 * balancing, Activity. Polls while it changes.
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
const refresh = () => Promise.all([queries.invalidateQueries({ queryKey: ['kubernetes-cluster', org.value, id.value] }), queries.invalidateQueries({ queryKey: ['kubernetes-rules', org.value, id.value] }),
  queries.invalidateQueries({ queryKey: ['billing-spend', org.value] })])
const tabs = [{ key: 'instances', label: 'Instances' }, { key: 'access', label: 'Access' }, { key: 'billing', label: 'Billing' }, { key: 'firewall', label: 'Firewall' },
  { key: 'port-forwarding', label: 'Port forwarding' }, { key: 'load-balancing', label: 'Load balancing' }, { key: 'activity', label: 'Activity' }] as const
const tab = computed(() => tabs.find((t) => t.key === route.params.tab)?.key ?? 'instances')
const canManage = computed(() => auth.can('resources.manage'))
const live = computed(() => !!cluster.value && !['deleted', 'failed'].includes(cluster.value.status))

// The rules on its IP: for the rule tabs, and the SSH port of each node.
const { data: rules } = useQuery({
  queryKey: computed(() => ['kubernetes-rules', org.value, id.value]),
  queryFn: () => kubernetesApi.rules(org.value, id.value),
  enabled: computed(() => live.value && !!cluster.value?.public_ip && ['instances', 'firewall', 'port-forwarding', 'load-balancing', 'access'].includes(tab.value)),
})
const sshPort = (n: ClusterNode) => rules.value?.port_forwarding.find((r) => r.virtual_machine_name === n.name && r.private_start === 22)?.public_start ?? null

// Cost: the rates it is billed at (from the API) and CloudBill's spend since the last invoice, grouped under the cluster.
const { data: spend } = useSpend(computed(() => auth.organization?.id), computed(() => auth.can('billing.view')))
const spent = computed(() => spend.value?.resources.find((r) => r.kind === 'kubernetes' && r.id === id.value) ?? null)
const currency = computed(() => cluster.value?.cost?.currency ?? spend.value?.currency ?? 'INR')
const money = (amount: string) => formatMoney(amount, currency.value)
const spentOn = (match: (part: string) => boolean) => {
  const parts = spent.value?.parts.filter((p) => match(p.part)) ?? []
  return parts.length ? addAmounts(parts.map((p) => p.amount)) : (spend.value ? '0.00' : null)
}
const costRows = computed(() => (cluster.value?.cost?.parts ?? []).map((p) => ({
  ...p,
  label: costPartLabel[p.part] ?? p.part,
  month: multiplyAmount(p.rate, p.quantity * 730),
  spent: spentOn((part) => (p.part === 'nodes' ? part.startsWith('node:') : p.part === 'disks' ? part.startsWith('disk:') : part === p.part)),
})))
// One more worker: a node and its disk, per hour and a month.
const perWorker = computed(() => {
  const parts = cluster.value?.cost?.parts ?? []
  const node = parts.find((p) => p.part === 'nodes')
  const disks = parts.find((p) => p.part === 'disks')
  if (!node) return null
  const hour = addAmounts([node.rate, ...(disks ? [multiplyAmount(disks.rate, Math.round(disks.quantity / node.quantity))] : [])])
  return { hour, month: multiplyAmount(hour, 730) }
})
// Each node billed this period, removed ones too (scaled down or by the autoscaler).
const nodeSpend = computed(() => {
  const byNode = new Map<string, string[]>()
  for (const p of spent.value?.parts ?? []) {
    const m = /^(node|disk):(.+)$/.exec(p.part)
    if (m) byNode.set(m[2]!, [...(byNode.get(m[2]!) ?? []), p.amount])
  }
  return [...byNode].map(([nodeId, amounts]) => ({ id: nodeId, node: cluster.value?.nodes?.find((n) => n.id === nodeId) ?? null, amount: addAmounts(amounts) }))
    .sort((a, b) => Number(!!b.node) - Number(!!a.node))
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
const configFile = computed(() => `${cluster.value?.name ?? 'cluster'}.kubeconfig`)
const kc = computed(() => `kubectl --kubeconfig ~/Downloads/${configFile.value}`)
const kubectlCommands = computed(() => [
  { label: 'Any command', command: `${kc.value} {COMMAND}` },
  { label: 'List pods', command: `${kc.value} get pods --all-namespaces` },
  { label: 'List nodes', command: `${kc.value} get nodes` },
  { label: 'List services', command: `${kc.value} get services --all-namespaces` },
])
// The dashboard needs a token: since Kubernetes 1.24 service-account tokens aren't made automatically.
const dashboardSteps = computed(() => [
  { label: 'Run the proxy on your computer', command: `${kc.value} proxy` },
  { label: 'Open in your browser', command: 'http://localhost:8001/api/v1/namespaces/kubernetes-dashboard/services/https:kubernetes-dashboard:/proxy/' },
  { label: 'Create a sign-in token (once)', note: 'Since Kubernetes 1.24 a service account token is not made automatically: this creates an admin service account and a long-lived token for it.',
    command: `${kc.value} apply -f - <<EOF
apiVersion: v1
kind: ServiceAccount
metadata:
  name: kubernetes-dashboard-admin-user
  namespace: kubernetes-dashboard
---
apiVersion: rbac.authorization.k8s.io/v1
kind: ClusterRoleBinding
metadata:
  name: kubernetes-dashboard-admin-user
roleRef:
  apiGroup: rbac.authorization.k8s.io
  kind: ClusterRole
  name: cluster-admin
subjects:
- kind: ServiceAccount
  name: kubernetes-dashboard-admin-user
  namespace: kubernetes-dashboard
---
apiVersion: v1
kind: Secret
type: kubernetes.io/service-account-token
metadata:
  name: kubernetes-dashboard-token
  namespace: kubernetes-dashboard
  annotations:
    kubernetes.io/service-account.name: kubernetes-dashboard-admin-user
EOF` },
  { label: 'Read the token to sign in', command: `${kc.value} -n kubernetes-dashboard get secret kubernetes-dashboard-token -o jsonpath='{.data.token}' | base64 --decode` },
])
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
  <div class="flex flex-col gap-5">
    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!cluster" class="h-64 rounded-[22px]" />

    <template v-else>
      <!-- One toolbar above everything, as on a machine's page: on the right, Refresh first, then the cluster's actions. -->
      <div class="-mx-1 flex min-h-10 items-center gap-2 overflow-x-auto px-1 py-0.5 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
        <RefreshButton class="ml-auto" :refresh="refresh" />
        <ClusterActions v-if="canManage" :org="org" :cluster="cluster" variant="buttons" />
      </div>

      <Alert v-if="cluster.status === 'failed'" variant="destructive">
        <AlertDescription>We couldn't create this cluster: {{ cluster.failure_message ?? 'the cloud reported an error.' }} Nothing was charged. <RouterLink :to="{ name: 'kubernetes.create' }" class="font-semibold underline">Try again</RouterLink></AlertDescription>
      </Alert>
      <Alert v-else-if="cluster.failure_message"><AlertDescription>The last action didn't work: {{ cluster.failure_message }}</AlertDescription></Alert>

      <div class="flex flex-wrap items-start gap-5">
        <!-- Who it is, how to reach it, what it runs on and what it costs: the same on every tab. -->
        <aside class="min-w-0 flex-[1_1_300px] overflow-hidden rounded-[22px] border bg-card lg:max-w-[340px]">
          <div class="flex flex-col items-center gap-2.5 bg-muted px-6 py-6 text-center">
            <span class="flex size-14 items-center justify-center rounded-2xl bg-card text-primary"><Boxes class="size-7" aria-hidden="true" /></span>
            <h1 class="max-w-full font-mono text-xl font-bold break-all">{{ cluster.name }}</h1>
            <StatusBadge :status="cluster.status" :busy="cluster.busy" />
            <p v-if="cluster.status === 'stopped'" class="text-[12px] text-muted-foreground">Still charged while stopped: its nodes, disks and address stay reserved. Delete it to stop the charges.</p>
          </div>

          <div class="flex flex-col gap-5 p-5 text-sm">
            <section v-if="live" aria-labelledby="connect" class="flex flex-col gap-3">
              <h2 id="connect" class="text-[12px] font-bold tracking-wider text-muted-foreground uppercase">Connect</h2>
              <dl class="flex flex-col gap-3">
                <div><dt class="text-[12px] text-muted-foreground">API endpoint</dt>
                  <dd class="flex items-center gap-2"><code class="min-w-0 truncate font-mono font-medium" :class="cluster.endpoint ? '' : 'text-muted-foreground'">{{ cluster.endpoint ?? 'When ready' }}</code><CopyButton v-if="cluster.endpoint" :text="cluster.endpoint" label="Copy endpoint" @copy="copy" /></dd></div>
                <div><dt class="text-[12px] text-muted-foreground">Public IPv4 (the cluster's)</dt>
                  <dd class="flex items-center gap-2"><span class="font-mono font-medium" :class="cluster.public_ip ? '' : 'text-muted-foreground'">{{ cluster.public_ip ?? 'When ready' }}</span><CopyButton v-if="cluster.public_ip" :text="cluster.public_ip" label="Copy address" @copy="copy" /></dd></div>
                <div><dt class="text-[12px] text-muted-foreground">kubeconfig</dt>
                  <dd><Button variant="outline" size="sm" class="mt-1" :disabled="cluster.status !== 'running'" @click="kubeconfig"><Download class="size-4" aria-hidden="true" />Download</Button>
                    <RouterLink :to="{ name: 'kubernetes.show', params: { cluster: cluster.id, tab: 'access' } }" class="ml-3 text-[13px] font-semibold text-primary hover:underline">How to use it</RouterLink></dd></div>
              </dl>
            </section>

            <section aria-labelledby="details" class="flex flex-col gap-3 border-t pt-4" :class="live ? '' : 'border-t-0 pt-0'">
              <h2 id="details" class="text-[12px] font-bold tracking-wider text-muted-foreground uppercase">Details</h2>
              <div class="flex items-center gap-3">
                <CountryFlag :code="cluster.region.country_code ?? null" size="lg" />
                <div class="min-w-0"><p class="text-[12px] text-muted-foreground">Region</p><p class="truncate font-medium">{{ cluster.region.name }}</p></div>
              </div>
              <dl class="flex flex-col gap-3">
                <div><dt class="text-[12px] text-muted-foreground">Kubernetes version</dt><dd class="font-mono font-medium">{{ cluster.version.name }}</dd></div>
                <div class="grid grid-cols-2 gap-3">
                  <div><dt class="text-[12px] text-muted-foreground">Control plane</dt><dd class="font-medium">{{ cluster.control_nodes }} node{{ cluster.control_nodes === 1 ? '' : 's' }}{{ cluster.ha ? ' · HA' : '' }}</dd></div>
                  <div><dt class="text-[12px] text-muted-foreground">Workers</dt><dd class="font-medium">{{ cluster.workers }}</dd></div>
                </div>
                <div><dt class="text-[12px] text-muted-foreground">Autoscaling</dt><dd class="font-medium">{{ cluster.autoscaling ? `On · ${cluster.autoscaling.min} to ${cluster.autoscaling.max} workers` : 'Off' }}</dd></div>
                <div><dt class="text-[12px] text-muted-foreground">Node plan</dt><dd class="font-medium">{{ cluster.plan.name }}</dd></div>
                <div class="grid grid-cols-2 gap-3">
                  <div><dt class="text-[12px] text-muted-foreground">CPU per node</dt><dd class="font-medium">{{ cluster.plan.cpu ?? '—' }} vCPU</dd></div>
                  <div><dt class="text-[12px] text-muted-foreground">Memory per node</dt><dd class="font-medium">{{ cluster.plan.memory_mb ? memory(cluster.plan.memory_mb) : '—' }}</dd></div>
                </div>
                <div v-if="cluster.nodes?.[0]?.disk_gb"><dt class="text-[12px] text-muted-foreground">Disk per node</dt><dd class="font-medium">{{ cluster.nodes[0].disk_gb }} GB</dd></div>
                <div v-if="cluster.ssh_key"><dt class="text-[12px] text-muted-foreground">SSH key</dt><dd><RouterLink :to="{ name: 'ssh-keys.index' }" class="font-medium text-primary hover:underline">{{ cluster.ssh_key }}</RouterLink></dd></div>
                <div><dt class="text-[12px] text-muted-foreground">ID</dt><dd class="flex items-center gap-2"><code class="min-w-0 truncate font-mono text-[13px] font-medium">{{ cluster.id }}</code><CopyButton :text="cluster.id" label="Copy ID" @copy="copy" /></dd></div>
                <div><dt class="text-[12px] text-muted-foreground">Created</dt><dd class="font-medium">{{ dateTimeText(cluster.created_at) }}</dd></div>
              </dl>
            </section>

            <section aria-labelledby="cost" class="flex flex-col gap-3 border-t pt-4">
              <h2 id="cost" class="text-[12px] font-bold tracking-wider text-muted-foreground uppercase">Cost</h2>
              <dl v-if="cluster.cost" class="flex flex-col gap-3">
                <div><dt class="text-[12px] text-muted-foreground">Now, hourly ({{ cluster.control_nodes + cluster.workers }} nodes)</dt><dd class="font-mono font-medium">{{ money(cluster.cost.per_hour) }}/h · about {{ money(cluster.cost.per_month) }}/mo</dd></div>
                <div v-if="cluster.cost.autoscaling"><dt class="text-[12px] text-muted-foreground">With autoscaling ({{ cluster.cost.autoscaling.min_workers }}–{{ cluster.cost.autoscaling.max_workers }} workers)</dt>
                  <dd class="font-mono font-medium">{{ money(cluster.cost.autoscaling.min_per_hour) }} – {{ money(cluster.cost.autoscaling.max_per_hour) }}/h</dd>
                  <dd class="font-mono text-[13px] text-muted-foreground">about {{ money(cluster.cost.autoscaling.min_per_month) }} – {{ money(cluster.cost.autoscaling.max_per_month) }}/mo</dd></div>
                <div v-if="spent"><dt class="text-[12px] text-muted-foreground">All parts, since last invoice</dt><dd class="font-mono font-medium">{{ money(spent.amount.amount) }}</dd></div>
              </dl>
              <p v-else class="text-[13px] text-muted-foreground">{{ live ? 'Prices are not available right now.' : 'No longer charged.' }}</p>
              <p class="text-[12px] text-muted-foreground">Before tax: the cluster, every node, their disks and the IP. Each part: <RouterLink :to="{ name: 'kubernetes.show', params: { cluster: cluster.id, tab: 'billing' } }" class="font-semibold text-primary hover:underline">Billing</RouterLink>.</p>
            </section>
          </div>
        </aside>

        <main class="flex min-w-0 flex-[999_1_560px] flex-col gap-4">
          <SectionTabs :model-value="tab" label="Cluster sections"
            :options="tabs.map((t) => ({ value: t.key, label: t.label, count: t.key === 'instances' ? String(cluster!.nodes?.length ?? 0) : null, to: { name: 'kubernetes.show', params: { cluster: cluster!.id, tab: t.key === 'instances' ? undefined : t.key } } }))" />

          <section v-if="tab === 'instances'" class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
            <SectionHeader title="Nodes" hint="The cluster's virtual machines, made and deleted with it: scale the cluster to add or remove them. Each is billed as a machine while it runs." />
            <p v-if="!cluster.nodes?.length" class="text-sm text-muted-foreground">No nodes yet: they appear as the cluster is created.</p>
            <div v-else class="table-bleed">
              <table class="list-table min-w-[820px]">
                <thead><tr><th>Node</th><th>Role</th><th>State</th><th>Disk</th><th>Private IP</th><th>SSH</th><th><span class="sr-only">Actions</span></th></tr></thead>
                <tbody>
                  <tr v-for="n in cluster.nodes" :key="n.id">
                    <td class="font-mono font-semibold">{{ n.name }}<span class="sub font-sans">{{ cluster.plan.name }} · joined {{ dateTimeShort(n.joined_at) }}</span></td>
                    <td>{{ roleLabel[n.role] ?? n.role }}</td>
                    <td><StatusBadge :status="n.state.toLowerCase()" /></td>
                    <td class="whitespace-nowrap">{{ n.disk_gb ? `${n.disk_gb} GB` : '—' }}</td>
                    <td class="font-mono">{{ n.private_ip ?? '—' }}</td>
                    <td class="font-mono">{{ sshPort(n) && cluster.public_ip ? `${cluster.public_ip}:${sshPort(n)}` : '—' }}</td>
                    <td class="w-px">
                      <!-- Console, then Remove as a red icon (row actions); its slot stays when a node can't be removed, so the buttons line up. -->
                      <div v-if="canManage" class="flex items-center justify-end gap-1">
                        <Button variant="ghost" size="sm" :disabled="cluster.status !== 'running' || n.state !== 'Running'" @click="openConsole(n)"><SquareTerminal class="size-4" aria-hidden="true" />Console</Button>
                        <Button v-if="n.role === 'worker' && canRemove" variant="danger-ghost" size="icon-sm" :aria-label="`Remove ${n.name}`" title="Remove this worker" @click="removing = n"><Trash2 class="size-4" aria-hidden="true" /></Button>
                        <span v-else class="size-8 shrink-0" aria-hidden="true" />
                      </div>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </section>

          <section v-else-if="tab === 'billing'" class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
            <SectionHeader title="Billing" hint="What the cluster costs at its current size: CloudBill's prices for your account, before tax.">
              <span class="rounded-full bg-secondary px-3 py-1.5 text-[13px] font-semibold text-secondary-foreground">Hourly</span>
            </SectionHeader>
            <p v-if="!cluster.cost" class="text-sm text-muted-foreground">{{ live ? 'Prices are not available right now.' : 'No longer charged.' }}</p>
            <div v-else class="table-bleed">
              <table class="list-table min-w-[560px]">
                <thead><tr><th>Part</th><th>Rate</th><th class="text-right">A month</th><th class="text-right font-semibold">Since last invoice</th></tr></thead>
                <tbody>
                  <tr v-for="r in costRows" :key="r.part">
                    <td><span class="font-medium">{{ r.label }}</span><span class="block text-[12px] text-muted-foreground">{{ r.quantity }} {{ r.unit }}{{ r.quantity === 1 ? '' : 's' }}{{ r.part === 'nodes' ? ` · ${cluster.plan.name}` : '' }}</span></td>
                    <td class="font-mono">{{ money(r.rate) }}/h per {{ r.unit }}</td>
                    <td class="text-right font-mono">{{ money(r.month) }}</td>
                    <td class="text-right font-mono">{{ r.spent ? money(r.spent) : '—' }}</td>
                  </tr>
                  <tr class="border-t-2 font-semibold"><td>Total</td><td class="font-mono">{{ money(cluster.cost.per_hour) }}/h</td><td class="text-right font-mono">{{ money(cluster.cost.per_month) }}</td><td class="text-right font-mono">{{ spent ? money(spent.amount.amount) : '—' }}</td></tr>
                </tbody>
              </table>
            </div>

            <div class="grid gap-3 sm:grid-cols-2">
              <div class="flex flex-col gap-1.5 rounded-2xl bg-muted p-4 text-sm">
                <p class="font-semibold">Scaling</p>
                <p class="text-muted-foreground">Each node is billed by the hour from when it joins until it is removed. <template v-if="perWorker">One more worker adds <span class="font-mono text-foreground">{{ money(perWorker.hour) }}/h</span> (about {{ money(perWorker.month) }} a month) with its disk; one fewer saves the same.</template> A new node plan bills every node at its rate from the change.</p>
              </div>
              <div class="flex flex-col gap-1.5 rounded-2xl bg-muted p-4 text-sm">
                <p class="font-semibold">Autoscaling {{ cluster.autoscaling ? `· ${cluster.autoscaling.min} to ${cluster.autoscaling.max} workers` : '· off' }}</p>
                <p v-if="cluster.cost?.autoscaling" class="text-muted-foreground">Kubernetes adds workers when pods can't be scheduled and removes idle ones. You pay only for the hours each node runs: <span class="font-mono text-foreground">{{ money(cluster.cost.autoscaling.min_per_hour) }}/h</span> at {{ cluster.cost.autoscaling.min_workers }} worker{{ cluster.cost.autoscaling.min_workers === 1 ? '' : 's' }} (about {{ money(cluster.cost.autoscaling.min_per_month) }} a month) up to <span class="font-mono text-foreground">{{ money(cluster.cost.autoscaling.max_per_hour) }}/h</span> at {{ cluster.cost.autoscaling.max_workers }} (about {{ money(cluster.cost.autoscaling.max_per_month) }} a month).</p>
                <p v-else class="text-muted-foreground">Turn it on to let Kubernetes add and remove workers between a minimum and maximum. Added workers are billed by the hour like any node{{ perWorker ? ` (${money(perWorker.hour)}/h each)` : '' }}; the maximum caps what it can cost.</p>
              </div>
            </div>
            <p class="text-[13px] text-muted-foreground">A stopped cluster stays billed: its nodes, disks and address stay reserved. Deleting it ends every charge.</p>

            <div v-if="nodeSpend.length" class="flex flex-col gap-2">
              <h3 class="text-sm font-semibold">Nodes billed since the last invoice</h3>
              <div class="table-bleed">
                <table class="list-table min-w-[420px]">
                  <thead><tr><th>Node</th><th class="text-right">Node and disk</th></tr></thead>
                  <tbody>
                    <tr v-for="n in nodeSpend" :key="n.id">
                      <td><span class="font-mono font-medium">{{ n.node?.name ?? 'A removed node' }}</span><span class="sub">{{ n.node ? roleLabel[n.node.role] : 'Removed by scaling or the autoscaler' }}</span></td>
                      <td class="text-right font-mono">{{ money(n.amount) }}</td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>
            <p class="text-[13px] text-muted-foreground"><template v-if="cluster.ready_at">Billed since {{ dateTimeShort(cluster.ready_at) }}.</template> Spend is CloudBill's estimate, updated through the day; your invoice is the final word.</p>
          </section>

          <div v-else-if="tab === 'access'" class="flex flex-col gap-4">
            <!-- As CloudStack's Access tab: kubeconfig, kubectl for the cluster's version, commands, the dashboard. -->
            <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
              <SectionHeader title="Download kubeconfig for the cluster" hint="The kubectl command-line tool uses kubeconfig files to find the information it needs to choose a cluster and talk to its API server. Keep it private: it gives admin access." />
              <Button class="self-start" :disabled="cluster.status !== 'running'" @click="kubeconfig"><Download class="size-4" aria-hidden="true" />Download {{ configFile }}</Button>
              <p v-if="cluster.status !== 'running'" class="text-[13px] text-muted-foreground">Available while the cluster runs.</p>
            </section>

            <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
              <SectionHeader :title="`Download kubectl for Kubernetes ${kubectlVersion}`" hint="The same version as the cluster. On Linux and macOS, make it executable: chmod +x kubectl." />
              <ul class="flex flex-col gap-2 text-sm">
                <li v-for="d in downloads" :key="d.url" class="flex flex-wrap items-center gap-x-3 gap-y-1">
                  <span class="w-40 font-medium">{{ d.label }} <span class="text-muted-foreground">({{ d.note }})</span></span>
                  <a :href="d.url" rel="noopener noreferrer" target="_blank" class="min-w-0 font-mono text-[13px] break-all text-primary hover:underline">{{ d.url }}</a>
                </li>
              </ul>
            </section>

            <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
              <SectionHeader title="kubectl and the kubeconfig file to access the cluster" :hint="`Give kubectl the file you downloaded (here ~/Downloads/${configFile}).`" />
              <div v-for="c in kubectlCommands" :key="c.label" class="flex flex-col gap-1.5">
                <p class="text-sm font-medium">{{ c.label }}</p>
                <div class="relative"><pre class="overflow-x-auto rounded-xl bg-muted p-3 pr-11 font-mono text-[13px]">{{ c.command }}</pre>
                  <button type="button" class="absolute top-2.5 right-3 text-muted-foreground hover:text-foreground" :aria-label="`Copy: ${c.label}`" @click="copy(c.command)"><Copy class="size-4" aria-hidden="true" /></button></div>
              </div>
            </section>

            <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
              <SectionHeader title="Kubernetes dashboard UI" hint="The web UI, reached through kubectl on your computer." />
              <div v-for="c in dashboardSteps" :key="c.label" class="flex flex-col gap-1.5">
                <p class="text-sm font-medium">{{ c.label }}</p>
                <p v-if="c.note" class="text-[13px] text-muted-foreground">{{ c.note }}</p>
                <div class="relative"><pre class="max-h-72 overflow-auto rounded-xl bg-muted p-3 pr-11 font-mono text-[13px]">{{ c.command }}</pre>
                  <button type="button" class="absolute top-2.5 right-3 text-muted-foreground hover:text-foreground" :aria-label="`Copy: ${c.label}`" @click="copy(c.command)"><Copy class="size-4" aria-hidden="true" /></button></div>
              </div>
              <p class="text-[13px] text-muted-foreground">More about the dashboard: <a href="https://kubernetes.io/docs/tasks/access-application-cluster/web-ui-dashboard/#accessing-the-dashboard-ui" rel="noopener noreferrer" target="_blank" class="font-semibold text-primary hover:underline">Accessing the dashboard UI</a>.</p>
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
        </main>
      </div>
    </template>
    <ConfirmDialog v-model:open="removeOpen" :title="`Remove ${removing?.name}?`" confirm="Remove node" destructive
      description="The cluster scales down by this worker: its pods move to the other workers, and it stops being billed once it is gone." @confirmed="removeNode" />
  </div>
</template>
