<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Boxes } from 'lucide-vue-next'
import { computed, nextTick, ref, watch } from 'vue'
import { useRouter } from 'vue-router'

import NotReadyAlert from '@/components/billing/NotReadyAlert.vue'
import CountryFlag from '@/components/catalog/CountryFlag.vue'
import FormField from '@/components/forms/FormField.vue'
import NotOffered from '@/components/layout/NotOffered.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import TargetProject from '@/components/projects/TargetProject.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { Switch } from '@/components/ui/switch'
import { errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { useAccountStatus } from '@/lib/billing'
import { computeApi, memory } from '@/lib/compute'
import { kubernetesApi } from '@/lib/kubernetes'
import { formatMoney, onboardingApi, scrollToTop } from '@/lib/onboarding'
import { useProjects } from '@/lib/projects'
import { startTask } from '@/lib/tasks'
import { useAuth } from '@/stores/auth'

/**
 * Create a Kubernetes cluster (docs/KUBERNETES.md): region, version, the nodes' plan (at least the version's minimum),
 * workers, HA, autoscaling, SSH key, node disk and name, with CloudBill's price as it changes. Billed hourly.
 */
const auth = useAuth()
const router = useRouter()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
const { data: options } = useQuery({ queryKey: computed(() => ['kubernetes-options', org.value]), queryFn: () => kubernetesApi.options(org.value), staleTime: 60 * 1000 })
const { data: onboarding } = useQuery({ queryKey: computed(() => ['onboarding', org.value]), queryFn: () => onboardingApi.state(org.value) })
const ready = computed(() => onboarding.value?.ready_for_service === true)
const { blocked } = useAccountStatus()
const { target } = useProjects(org)
const projectId = computed(() => target.value?.id ?? '')
const { data: keys } = useQuery({ queryKey: computed(() => ['ssh-keys', org.value, projectId.value]), queryFn: () => computeApi.sshKeys(org.value, projectId.value) })

const form = ref({ region: '', version: '', plan: '', workers: 2, ha: false, autoscaling: false, min: 1, max: 4, key: '', disk: 30, name: '' })
const region = computed(() => options.value?.regions.find((r) => r.id === form.value.region))
const version = computed(() => region.value?.versions.find((v) => v.id === form.value.version))
const plans = computed(() => (region.value?.plans ?? []).filter((p) => !version.value || (p.cpu >= version.value.min_cpu && p.memory_mb >= version.value.min_memory_mb)))
const plan = computed(() => plans.value.find((p) => p.id === form.value.plan))
watch(options, (o) => { form.value.region ||= o?.regions[0]?.id ?? '' }, { immediate: true })
watch(region, (r) => { if (!r?.versions.some((v) => v.id === form.value.version)) form.value.version = r?.versions[0]?.id ?? '' }, { immediate: true })
watch(plans, (list) => { if (!list.some((p) => p.id === form.value.plan)) form.value.plan = list[0]?.id ?? '' }, { immediate: true })
watch(version, (v) => { if (!v?.supports_ha) form.value.ha = false; if (!v?.supports_autoscaling) form.value.autoscaling = false })
const needsDisk = computed(() => (plan.value?.disk_gb ?? 0) <= 0)
const nodes = computed(() => (form.value.ha ? 3 : 1) + form.value.workers)

const { data: estimate, isFetching, error: estimateError } = useQuery({
  queryKey: computed(() => ['kubernetes-estimate', org.value, form.value.region, form.value.plan, form.value.workers, form.value.ha, needsDisk.value ? form.value.disk : null]),
  queryFn: () => kubernetesApi.estimate(org.value, { region_id: form.value.region, size_id: form.value.plan, workers: form.value.workers, ha: form.value.ha, node_disk_gb: needsDisk.value ? form.value.disk : null }),
  enabled: computed(() => !!form.value.region && !!form.value.plan && form.value.workers >= 1),
  retry: (count, e) => !fieldErrors(e) && count < 3,
})

const errors = ref<FieldErrors>({})
const failure = ref('')
const busy = ref(false)
async function create(): Promise<void> {
  busy.value = true
  errors.value = {}
  failure.value = ''
  try {
    const f = form.value
    await kubernetesApi.create(org.value, { name: f.name.trim(), region_id: f.region, kubernetes_version_id: f.version, size_id: f.plan, workers: f.workers, ha: f.ha,
      autoscaling: f.autoscaling, min_workers: f.autoscaling ? f.min : null, max_workers: f.autoscaling ? f.max : null, ssh_key_id: f.key || null,
      node_disk_gb: needsDisk.value ? f.disk : null, project_id: projectId.value || null })
    queries.invalidateQueries({ queryKey: ['kubernetes', org.value] })
    startTask(`Creating cluster ${f.name.trim()}`)
    await router.push({ name: 'kubernetes.index' })
  } catch (e) {
    errors.value = fieldErrors(e) ?? {}
    failure.value = Object.keys(errors.value).length ? '' : errorMessage(e)
    await nextTick()
    scrollToTop()
  } finally {
    busy.value = false
  }
}
const choice = (on: boolean) => (on ? 'border-primary bg-accent ring-1 ring-primary' : 'bg-card hover:bg-muted')
</script>

<template>
  <div class="flex flex-col gap-6">
    <div>
      <h1 class="text-[26px] font-bold tracking-tight">Create a Kubernetes cluster</h1>
      <p class="mt-1 text-muted-foreground">A managed cluster in one region: its control plane and worker nodes run as machines in your account, on their own network with a public IP for the API.</p>
    </div>
    <NotReadyAlert v-if="onboarding && !ready" :state="onboarding" what="Kubernetes clusters" />
    <Alert v-if="failure" variant="destructive"><AlertDescription>{{ failure }}</AlertDescription></Alert>
    <Alert v-if="Object.keys(errors).length" variant="destructive"><AlertDescription><ul class="list-disc pl-5"><li v-for="(message, field) in errors" :key="field">{{ message }}</li></ul></AlertDescription></Alert>

    <div v-if="!options" class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_340px]"><Skeleton class="h-96 rounded-[22px]" /><Skeleton class="h-72 rounded-[22px]" /></div>
    <NotOffered v-else-if="!options.regions.length" :icon="Boxes" title="Kubernetes isn't available yet"
      description="Managed Kubernetes clusters aren't offered right now." :alternative="{ label: 'Create a machine', to: { name: 'virtual-machines.create' } }"
      :ask="{ category: 'machines', subject: 'Please enable Kubernetes clusters for us' }" />
    <div v-else class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_340px]">
      <div class="flex flex-col gap-5">
        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Region" hint="Where the nodes run." />
          <div role="radiogroup" aria-label="Region" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <button v-for="r in options.regions" :key="r.id" type="button" role="radio" :aria-checked="form.region === r.id" class="rounded-2xl border p-4 text-left" :class="choice(form.region === r.id)" @click="form.region = r.id">
              <span class="flex items-center gap-2 font-semibold"><CountryFlag :code="r.country_code" size="sm" />{{ r.name }}</span>
            </button>
          </div>
        </section>

        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Kubernetes version" hint="You can upgrade to a newer version later." />
          <div role="radiogroup" aria-label="Kubernetes version" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <button v-for="v in region?.versions ?? []" :key="v.id" type="button" role="radio" :aria-checked="form.version === v.id" class="flex flex-col gap-1 rounded-2xl border p-4 text-left" :class="choice(form.version === v.id)" @click="form.version = v.id">
              <span class="font-mono font-semibold">{{ v.name }}</span>
              <span class="text-[13px] text-muted-foreground">Nodes need {{ v.min_cpu }} vCPU and {{ memory(v.min_memory_mb) }} at least</span>
            </button>
          </div>
        </section>

        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Node plan" hint="Every node, control plane and workers, runs on this plan and is billed as a machine." />
          <p v-if="!plans.length" class="text-sm text-muted-foreground">No plan in this region is large enough for this version.</p>
          <div role="radiogroup" aria-label="Node plan" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <button v-for="p in plans" :key="p.id" type="button" role="radio" :aria-checked="form.plan === p.id" class="flex flex-col gap-1 rounded-2xl border p-4 text-left" :class="choice(form.plan === p.id)" @click="form.plan = p.id">
              <span class="font-semibold">{{ p.name }}</span>
              <span class="font-mono text-[13px] text-muted-foreground">{{ p.cpu }} vCPU · {{ memory(p.memory_mb) }}{{ p.disk_gb ? ` · ${p.disk_gb} GB` : '' }}</span>
              <span v-if="p.price_per_hour" class="mt-1"><span class="font-mono font-bold">{{ formatMoney(p.price_per_hour.amount, p.price_per_hour.currency) }}</span><span class="text-[13px] text-muted-foreground">/h per node</span></span>
            </button>
          </div>
        </section>

        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Nodes" hint="Workers run your pods; the control plane runs Kubernetes itself." />
          <FormField id="workers" label="Worker nodes" :error="errors.workers" :hint="`1 to ${options.max_workers}. You can scale later.`">
            <Input id="workers" v-model.number="form.workers" type="number" min="1" :max="options.max_workers" class="h-10 max-w-32" />
          </FormField>
          <label class="flex items-start justify-between gap-4 rounded-2xl border p-4" :class="version?.supports_ha ? '' : 'opacity-60'">
            <span><span class="block font-semibold">High availability</span><span class="text-[13px] text-muted-foreground">3 control-plane nodes behind a load balancer instead of 1, so the cluster keeps working if one fails. Chosen now: it can't change later.</span></span>
            <Switch v-model="form.ha" :disabled="!version?.supports_ha" aria-label="High availability" />
          </label>
          <label class="flex items-start justify-between gap-4 rounded-2xl border p-4" :class="version?.supports_autoscaling ? '' : 'opacity-60'">
            <span><span class="block font-semibold">Autoscaling</span><span class="text-[13px] text-muted-foreground">Add workers when pods can't be scheduled and remove idle ones, between a minimum and maximum. Turned on once the cluster runs.</span></span>
            <Switch v-model="form.autoscaling" :disabled="!version?.supports_autoscaling" aria-label="Autoscaling" />
          </label>
          <div v-if="form.autoscaling" class="grid max-w-sm grid-cols-2 gap-3">
            <FormField id="min-workers" label="Minimum workers" :error="errors.min_workers"><Input id="min-workers" v-model.number="form.min" type="number" min="1" class="h-10" /></FormField>
            <FormField id="max-workers" label="Maximum workers" :error="errors.max_workers"><Input id="max-workers" v-model.number="form.max" type="number" min="1" class="h-10" /></FormField>
          </div>
          <FormField v-if="needsDisk" id="node-disk" label="Disk per node (GB)" :error="errors.node_disk_gb" hint="10 to 500 GB, billed like volumes.">
            <Input id="node-disk" v-model.number="form.disk" type="number" min="10" max="500" class="h-10 max-w-32" />
          </FormField>
        </section>

        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Name and access" hint="Download the kubeconfig from the cluster's page once it runs." />
          <FormField id="cluster-name" label="Name" :error="errors.name" hint="Lowercase letters, digits and dashes; it names the nodes too.">
            <Input id="cluster-name" v-model="form.name" class="h-10 max-w-md font-mono" placeholder="prod" autocomplete="off" spellcheck="false" :aria-invalid="!!errors.name" />
          </FormField>
          <FormField id="cluster-key" label="SSH key" optional :error="errors.ssh_key_id" hint="To sign in to the nodes as user cloud (port 2222 and up on the cluster's IP).">
            <Select v-model="form.key">
              <SelectTrigger id="cluster-key" class="h-10 w-full max-w-md"><SelectValue placeholder="No SSH key" /></SelectTrigger>
              <SelectContent empty="No SSH keys yet: add one under SSH key pairs."><SelectItem v-for="k in keys ?? []" :key="k.id" :value="k.id">{{ k.name }} ({{ k.type.replace('ssh-', '') }})</SelectItem></SelectContent>
            </Select>
          </FormField>
        </section>
      </div>

      <aside class="flex flex-col gap-4 rounded-[22px] border bg-card p-6 lg:sticky lg:top-6" aria-label="Summary">
        <h2 class="text-[17px] font-bold">Summary</h2>
        <dl class="flex flex-col gap-2.5 text-sm">
          <TargetProject />
          <div class="flex gap-3"><dt class="text-muted-foreground">Region</dt><dd class="ml-auto">{{ region?.name ?? '—' }}</dd></div>
          <div class="flex gap-3"><dt class="text-muted-foreground">Version</dt><dd class="ml-auto font-mono">{{ version?.name ?? '—' }}</dd></div>
          <div class="flex gap-3"><dt class="text-muted-foreground">Nodes</dt><dd class="ml-auto font-mono">{{ form.ha ? 3 : 1 }} control + {{ form.workers }} workers</dd></div>
          <div class="flex gap-3"><dt class="text-muted-foreground">Each node</dt><dd class="ml-auto font-mono">{{ plan ? `${plan.cpu} vCPU · ${memory(plan.memory_mb)}` : '—' }}</dd></div>
          <div v-if="form.autoscaling" class="flex gap-3"><dt class="text-muted-foreground">Autoscaling</dt><dd class="ml-auto font-mono">{{ form.min }}–{{ form.max }} workers</dd></div>
        </dl>
        <div class="rounded-2xl bg-muted p-4">
          <p class="text-[13px] text-muted-foreground">About a month (730 h), {{ nodes }} nodes</p>
          <p class="font-mono text-2xl font-bold" :class="isFetching ? 'opacity-60' : ''">{{ estimate ? formatMoney(estimate.per_month, estimate.currency) : '—' }}</p>
          <p v-if="estimate" class="font-mono text-[13px] text-muted-foreground">{{ formatMoney(estimate.per_hour, estimate.currency) }} an hour</p>
          <p v-if="estimateError" class="mt-1 text-[13px] text-destructive">{{ Object.values(fieldErrors(estimateError) ?? {})[0] ?? errorMessage(estimateError) }}</p>
        </div>
        <p class="text-[13px] text-muted-foreground">Plus tax, billed hourly: the cluster, each node as a machine{{ needsDisk ? ', their disks' : '' }} and its public IP. Nodes added by scaling or autoscaling are billed while they run.</p>
        <Button class="h-11" :disabled="busy || !ready || blocked || !form.name.trim() || !form.plan || !form.version" @click="create">{{ busy ? 'Creating…' : 'Create cluster' }}</Button>
      </aside>
    </div>
  </div>
</template>
