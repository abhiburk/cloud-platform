<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Layers } from 'lucide-vue-next'
import { computed, nextTick, ref, watch } from 'vue'
import { RouterLink, useRouter } from 'vue-router'

import PoliciesEditor from '@/components/autoscale/PoliciesEditor.vue'
import NotReadyAlert from '@/components/billing/NotReadyAlert.vue'
import CountryFlag from '@/components/catalog/CountryFlag.vue'
import OsVersionSelect from '@/components/compute/OsVersionSelect.vue'
import FormField from '@/components/forms/FormField.vue'
import NoticeBox from '@/components/layout/NoticeBox.vue'
import NotOffered from '@/components/layout/NotOffered.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import TargetProject from '@/components/projects/TargetProject.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/skeleton'
import { Switch } from '@/components/ui/switch'
import { Textarea } from '@/components/ui/textarea'
import { errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { autoscaleApi, newPolicy, type Policy } from '@/lib/autoscale'
import { useAccountStatus } from '@/lib/billing'
import { affinityApi, computeApi, memory } from '@/lib/compute'
import { multiplyAmount } from '@/lib/money'
import { formatMoney, onboardingApi, scrollToTop } from '@/lib/onboarding'
import { useProjects } from '@/lib/projects'
import { startTask } from '@/lib/tasks'
import { useAuth } from '@/stores/auth'

/**
 * Create an autoscale group (docs/MACHINE_AUTOSCALING.md), in the machine flow's order and CloudStack's fields: zone,
 * template, compute plan, disk, network, load balancer, scale-up and scale-down policies (each with conditions),
 * advanced (SSH keys, affinity groups, user data), then name, expunge grace period, size and polling interval. Each
 * machine is billed hourly as a machine while the group has it.
 */
const auth = useAuth()
const router = useRouter()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
const { data: catalog } = useQuery({ queryKey: computed(() => ['catalog', org.value]), queryFn: () => computeApi.catalog(org.value), staleTime: 5 * 60 * 1000 })
const { data: options } = useQuery({ queryKey: computed(() => ['autoscale-options', org.value]), queryFn: () => autoscaleApi.options(org.value), staleTime: 60_000 })
const { data: onboarding } = useQuery({ queryKey: computed(() => ['onboarding', org.value]), queryFn: () => onboardingApi.state(org.value) })
const ready = computed(() => onboarding.value?.ready_for_service === true)
const { blocked } = useAccountStatus()
const { target } = useProjects(org)
const projectId = computed(() => target.value?.id)
const { data: keys } = useQuery({ queryKey: computed(() => ['ssh-keys', org.value, projectId.value]), queryFn: () => computeApi.sshKeys(org.value, projectId.value) })

const form = ref({ region: '', image: '', size: '', disk: 30, network: '', lb: '', keys: [] as string[], affinity: [] as string[], userData: '',
  name: '', expunge: 30, min: 1, max: 3, interval: 30 })
const policies = ref<Policy[]>([])
const advanced = ref(false)

// 1. Zone: the catalog's regions with a network for a group.
const regions = computed(() => (catalog.value?.regions ?? []).filter((r) => (options.value?.networks ?? []).some((n) => n.region.id === r.id)))
watch(regions, (r) => { if (!r.some((x) => x.id === form.value.region)) form.value.region = r[0]?.id ?? '' }, { immediate: true })
const region = computed(() => regions.value.find((r) => r.id === form.value.region))
// 2. Template: the zone's images without a licence, grouped by operating system as when creating a machine.
const imagesHere = computed(() => (catalog.value?.images ?? []).filter((i) => !i.licence && i.regions.some((r) => r.region_id === form.value.region)))
const osGroups = computed(() => {
  const groups: { os: string; family: string; icon: string | null; versions: typeof imagesHere.value }[] = []
  for (const i of imagesHere.value) {
    const g = groups.find((x) => x.os === i.os_name)
    if (g) g.versions.push(i)
    else groups.push({ os: i.os_name, family: i.os_family, icon: i.icon_url, versions: [i] })
  }
  return groups
})
const image = computed(() => imagesHere.value.find((i) => i.name === form.value.image))
watch(imagesHere, (i) => { if (!i.some((x) => x.name === form.value.image)) form.value.image = i[0]?.name ?? '' }, { immediate: true })
const chosenVersion = ref<Record<string, string>>({})
const pickOs = (g: { os: string; versions: { name: string }[] }) => { form.value.image = chosenVersion.value[g.os] ?? g.versions[0]!.name }
const pickVersion = (os: string, name: unknown) => { chosenVersion.value[os] = String(name); form.value.image = String(name) }
// 3. Compute plan: fixed plans priced hourly (CloudStack's autoscaling needs a fixed offering).
const sizesHere = computed(() => (catalog.value?.sizes ?? []).filter((s) => s.region_ids.includes(form.value.region)))
const usableSize = (s: (typeof sizesHere.value)[number]) => !s.custom && !!s.prices.hourly && !(s.disk_gb > 0 && image.value && image.value.min_disk_gb > s.disk_gb)
watch(sizesHere, (s) => { if (!s.some((x) => x.id === form.value.size && usableSize(x))) form.value.size = s.find(usableSize)?.id ?? '' }, { immediate: true })
const size = computed(() => sizesHere.value.find((s) => s.id === form.value.size))
const needsDisk = computed(() => !!size.value && size.value.disk_gb <= 0)
const minBoot = computed(() => Math.max(image.value?.min_disk_gb ?? 10, catalog.value?.disk?.min_boot_gb ?? 10))
watch(minBoot, (m) => { if (form.value.disk < m) form.value.disk = m }, { immediate: true })
// 4. Disk, for plans without one: a storage plan's size (as for volumes) or a custom size, billed per GB like volumes.
const diskPlans = computed(() => [...new Set((catalog.value?.storage_classes ?? []).flatMap((c) => c.plans).filter((p) => p.region_ids.includes(form.value.region)).map((p) => p.size_gb))]
  .filter((gb) => gb >= minBoot.value && gb <= 1000).sort((a, b) => a - b))
const customDisk = ref(false)
watch(diskPlans, (plans) => { if (!customDisk.value && !plans.includes(form.value.disk)) { if (plans.length) form.value.disk = plans[0]!; else customDisk.value = true } }, { immediate: true })
const diskHour = computed(() => catalog.value?.disk?.prices.hourly?.amount ?? null)
// 5. Network and 6. load balancer: the zone's (and project's) networks, and their load balancers free for a group.
const networks = computed(() => (options.value?.networks ?? []).filter((n) => n.region.id === form.value.region && (!projectId.value || !n.project_id || n.project_id === projectId.value)))
watch(networks, (n) => { if (!n.some((x) => x.id === form.value.network)) form.value.network = (n.find((x) => x.load_balancers.length) ?? n[0])?.id ?? '' }, { immediate: true })
const network = computed(() => networks.value.find((n) => n.id === form.value.network))
watch(network, (n) => {
  if (!n?.load_balancers.some((l) => l.id === form.value.lb)) form.value.lb = n?.load_balancers[0]?.id ?? ''
  const counters = n?.counters ?? []
  if (!policies.value.length || policies.value.some((p) => p.conditions.some((c) => !counters.some((k) => k.id === c.counter_id)))) {
    policies.value = [newPolicy('ScaleUp', counters), newPolicy('ScaleDown', counters)]   // counters differ by network kind
  }
}, { immediate: true })
const lb = computed(() => network.value?.load_balancers.find((l) => l.id === form.value.lb))
// 9. Advanced: affinity groups of the zone.
const { data: affinity } = useQuery({ queryKey: computed(() => ['affinity-groups', org.value, form.value.region]), queryFn: () => affinityApi.list(org.value, form.value.region), enabled: computed(() => advanced.value && !!form.value.region) })
const affinityHere = computed(() => (affinity.value?.data ?? []).filter((a) => a.status === 'ready'))
const toggle = (list: string[], id: string, on: boolean) => (on ? [...new Set([...list, id])] : list.filter((x) => x !== id))

/** An hour at the minimum and maximum: the plan and, for plans without a disk, the disk per GB. */
const range = computed(() => {
  const plan = size.value?.prices.hourly?.amount
  if (!plan) return null
  const gb = catalog.value?.disk?.prices.hourly?.amount
  const one = needsDisk.value && gb ? (Number(plan.amount) + Number(gb.amount) * form.value.disk).toFixed(6) : plan.amount
  return { currency: plan.currency, min: multiplyAmount(String(Number(one)), form.value.min || 0), max: multiplyAmount(String(Number(one)), form.value.max || 0) }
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
    await autoscaleApi.create(org.value, { name: f.name.trim(), project_id: target.value?.id ?? null, region_id: f.region,
      image_id: image.value?.regions.find((r) => r.region_id === f.region)?.image_id ?? '', size_id: f.size, boot_disk_gb: needsDisk.value ? f.disk : null,
      network_id: f.network, load_balancer_id: f.lb, policies: policies.value, ssh_key_ids: advanced.value ? f.keys : [], affinity_group_ids: advanced.value ? f.affinity : [],
      user_data: advanced.value && f.userData.trim() ? f.userData : null, expunge_grace_seconds: f.expunge, min_members: f.min, max_members: f.max, interval_seconds: f.interval })
    queries.invalidateQueries({ queryKey: ['autoscale-groups', org.value] })
    startTask(`Creating autoscale group ${f.name.trim()}`)
    await router.push({ name: 'autoscale.index' })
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
const chip = 'rounded-full bg-secondary px-3 py-1.5 text-[13px] font-semibold text-secondary-foreground'
</script>

<template>
  <div class="flex flex-col gap-6">
    <div>
      <h1 class="text-[26px] font-bold tracking-tight">Create an autoscale group</h1>
      <p class="mt-1 text-muted-foreground">Machines behind a load balancer that the cloud adds and removes as its policies say, between a minimum and a maximum.</p>
    </div>
    <NotReadyAlert v-if="onboarding && !ready" :state="onboarding" what="autoscale groups" />
    <Alert v-if="failure" variant="destructive"><AlertDescription>{{ failure }}</AlertDescription></Alert>
    <Alert v-if="Object.keys(errors).length" variant="destructive"><AlertDescription><ul class="list-disc pl-5"><li v-for="(message, field) in errors" :key="field">{{ message }}</li></ul></AlertDescription></Alert>

    <div v-if="!options || !catalog" class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_340px]"><Skeleton class="h-96 rounded-[22px]" /><Skeleton class="h-72 rounded-[22px]" /></div>
    <NotOffered v-else-if="!regions.length" :icon="Layers" title="No network for an autoscale group yet"
      description="An autoscale group runs in an isolated network or VPC tier that is ready, behind one of its load balancers. Create a network first."
      :ask="{ category: 'machines', subject: 'Help with autoscale groups' }" :alternative="{ label: 'Create a network', to: { name: 'networks.create' } }" />
    <div v-else class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_340px]">
      <div class="flex flex-col gap-5">
        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="1. Zone" hint="Where the group's machines run."><span v-if="region" :class="chip">✓ {{ region.name }}</span></SectionHeader>
          <div role="radiogroup" aria-label="Zone" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <button v-for="r in regions" :key="r.id" type="button" role="radio" :aria-checked="form.region === r.id" class="rounded-2xl border p-4 text-left" :class="choice(form.region === r.id)" @click="form.region = r.id">
              <span class="flex items-center gap-2 font-semibold"><CountryFlag :code="r.country_code" :icon="r.icon_url" size="sm" />{{ r.name }}</span>
              <span class="block text-[13px] text-muted-foreground">{{ r.location ?? r.code }}</span>
            </button>
          </div>
        </section>

        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="2. Template" hint="Every machine is made from it. Templates with a licence (Windows) aren't available for autoscaling."><span v-if="image" :class="chip">✓ {{ image.name }}</span></SectionHeader>
          <p v-if="!osGroups.length" class="text-sm text-muted-foreground">No templates are offered in this zone.</p>
          <div role="radiogroup" aria-label="Template" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <div v-for="g in osGroups" :key="g.os" role="radio" tabindex="0" :aria-checked="image?.os_name === g.os" :aria-label="g.os"
              class="flex cursor-pointer flex-col gap-3 rounded-2xl border p-4 text-left outline-none focus-visible:ring-2 focus-visible:ring-ring" :class="choice(image?.os_name === g.os)"
              @click="pickOs(g)" @keydown.enter.prevent="pickOs(g)" @keydown.space.prevent="pickOs(g)">
              <span class="flex items-center gap-3">
                <img v-if="g.icon" :src="g.icon" alt="" class="size-10 shrink-0 rounded-xl object-contain" />
                <span v-else class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-secondary font-mono text-sm font-bold text-primary">{{ g.os.slice(0, 2) }}</span>
                <span><span class="block font-semibold">{{ g.os }}</span><span class="block text-[13px] text-muted-foreground capitalize">{{ g.family }}</span></span>
              </span>
              <OsVersionSelect :os="g.os" :versions="g.versions" :active="image?.os_name === g.os"
                :model-value="g.versions.some((v) => v.name === form.image) ? form.image : (chosenVersion[g.os] ?? g.versions[0]!.name)" @update:model-value="pickVersion(g.os, $event)" />
            </div>
          </div>
        </section>

        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="3. Compute plan" hint="Each machine's CPU and memory, billed hourly per machine. Custom plans aren't supported for autoscaling."><span v-if="size" :class="chip">✓ {{ size.name }}</span></SectionHeader>
          <div role="radiogroup" aria-label="Compute plan" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <button v-for="s in sizesHere" :key="s.id" type="button" role="radio" :aria-checked="form.size === s.id" :disabled="!usableSize(s)"
              class="flex flex-col gap-2 rounded-2xl border p-4 text-left disabled:cursor-not-allowed disabled:opacity-50" :class="choice(form.size === s.id)" @click="form.size = s.id">
              <span class="font-semibold">{{ s.name }}</span>
              <span v-if="s.custom" class="text-[13px] text-muted-foreground">Custom: not for autoscaling</span>
              <span v-else class="flex gap-3 font-mono text-[13px] text-muted-foreground"><span>{{ s.cpu }} vCPU</span><span>{{ memory(s.memory_mb) }}</span><span v-if="s.disk_gb">{{ s.disk_gb }} GB SSD</span></span>
              <span v-if="!s.custom && s.prices.hourly"><span class="font-mono text-lg font-bold">{{ formatMoney(s.prices.hourly.amount.amount, s.prices.hourly.amount.currency) }}</span><span class="text-sm text-muted-foreground">/h per machine</span></span>
              <span v-else-if="!s.custom" class="text-[13px] text-muted-foreground">Not offered hourly</span>
            </button>
          </div>
        </section>

        <section v-if="size" class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="4. Disk" :hint="needsDisk ? `Each machine's boot disk, billed hourly like volumes${diskHour ? ` (${formatMoney(diskHour.amount, diskHour.currency)} per GB/h)` : ''}.` : 'Each machine\'s boot disk.'"><span v-if="needsDisk" :class="chip">✓ {{ form.disk }} GB</span></SectionHeader>
          <p v-if="!needsDisk" class="text-sm text-muted-foreground">This plan includes its boot disk ({{ size.disk_gb }} GB).</p>
          <template v-else>
            <div role="radiogroup" aria-label="Disk" class="grid gap-3 sm:grid-cols-3 xl:grid-cols-4">
              <button v-for="gb in diskPlans" :key="gb" type="button" role="radio" :aria-checked="!customDisk && form.disk === gb" class="rounded-2xl border p-4 text-left" :class="choice(!customDisk && form.disk === gb)" @click="customDisk = false; form.disk = gb">
                <span class="block font-semibold">{{ gb }} GB</span>
                <span v-if="diskHour" class="font-mono text-[13px] text-muted-foreground">{{ formatMoney(multiplyAmount(diskHour.amount, gb), diskHour.currency) }}/h</span>
              </button>
              <button type="button" role="radio" :aria-checked="customDisk" class="rounded-2xl border p-4 text-left" :class="choice(customDisk)" @click="customDisk = true">
                <span class="block font-semibold">Custom size</span>
                <span class="text-[13px] text-muted-foreground">{{ minBoot }} to 1000 GB</span>
              </button>
            </div>
            <FormField v-if="customDisk" id="asg-disk" label="Boot disk per machine (GB)" :error="errors.boot_disk_gb" :hint="`${minBoot} to 1000 GB.`">
              <Input id="asg-disk" v-model.number="form.disk" type="number" :min="minBoot" max="1000" class="h-10 max-w-32" />
            </FormField>
            <p v-else-if="errors.boot_disk_gb" class="text-sm font-medium text-destructive">{{ errors.boot_disk_gb }}</p>
          </template>
        </section>

        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="5. Network" hint="The isolated network or VPC tier the machines join."><span v-if="network" :class="chip">✓ {{ network.name }}</span></SectionHeader>
          <div role="radiogroup" aria-label="Network" class="grid gap-3 sm:grid-cols-2">
            <button v-for="n in networks" :key="n.id" type="button" role="radio" :aria-checked="form.network === n.id" class="flex flex-col gap-1 rounded-2xl border p-4 text-left" :class="choice(form.network === n.id)" @click="form.network = n.id">
              <span class="font-semibold">{{ n.name }}</span>
              <span class="font-mono text-[13px] text-muted-foreground">{{ n.cidr }} · {{ n.kind === 'vpc_tier' ? 'VPC tier' : 'Isolated' }} · {{ n.load_balancers.length }} free load {{ n.load_balancers.length === 1 ? 'balancer' : 'balancers' }}</span>
            </button>
          </div>
        </section>

        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="6. Load balancer" hint="The group fills it with its machines: traffic on its address and port is spread across them."><span v-if="lb" :class="chip">✓ {{ lb.name }}</span></SectionHeader>
          <NoticeBox v-if="network && !network.load_balancers.length">This network has no load balancer free for a group. Add one without machines on one of its
            <RouterLink :to="{ name: 'networks.show', params: { network: network.id } }" class="font-semibold underline">public IPs</RouterLink>, then come back.</NoticeBox>
          <div role="radiogroup" aria-label="Load balancer" class="grid gap-3 sm:grid-cols-2">
            <button v-for="l in network?.load_balancers ?? []" :key="l.id" type="button" role="radio" :aria-checked="form.lb === l.id" class="flex flex-col gap-1 rounded-2xl border p-4 text-left" :class="choice(form.lb === l.id)" @click="form.lb = l.id">
              <span class="font-semibold">{{ l.name }}</span>
              <span class="font-mono text-[13px] text-muted-foreground">{{ l.address }}:{{ l.public_port }} → port {{ l.private_port }} · {{ l.algorithm }}</span>
            </button>
          </div>
          <p v-if="errors.load_balancer_id" class="text-sm font-medium text-destructive">{{ errors.load_balancer_id }}</p>
        </section>

        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="7. Scale-up policies" hint="A machine is added when all conditions of a policy hold for its duration." />
          <PoliciesEditor v-model="policies" action="ScaleUp" :counters="network?.counters ?? []" :errors="errors" />
        </section>
        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="8. Scale-down policies" hint="A machine is removed when all conditions of a policy hold for its duration." />
          <PoliciesEditor v-model="policies" action="ScaleDown" :counters="network?.counters ?? []" :errors="errors" />
          <p v-if="errors.policies" class="text-sm font-medium text-destructive">{{ errors.policies }}</p>
        </section>

        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <label class="flex items-start justify-between gap-4">
            <span><span class="block text-[17px] font-bold">9. Advanced mode</span><span class="text-[13px] text-muted-foreground">SSH key pairs, affinity groups and user data for the machines.</span></span>
            <Switch v-model="advanced" aria-label="Advanced mode" />
          </label>
          <template v-if="advanced">
            <FormField id="asg-keys" label="SSH key pairs" optional :error="errors.ssh_key_ids" tooltip="Keys put on every machine, to sign in with.">
              <div id="asg-keys" class="flex flex-col gap-2">
                <label v-for="k in keys ?? []" :key="k.id" class="flex items-center gap-2 text-sm"><Checkbox :model-value="form.keys.includes(k.id)" @update:model-value="(v) => (form.keys = toggle(form.keys, k.id, v === true))" />{{ k.name }} <span class="text-muted-foreground">({{ k.type.replace('ssh-', '') }})</span></label>
                <p v-if="!(keys ?? []).length" class="text-sm text-muted-foreground">No SSH keys yet: add one under <RouterLink :to="{ name: 'ssh-keys.index' }" class="font-semibold underline">SSH key pairs</RouterLink>.</p>
              </div>
            </FormField>
            <FormField id="asg-affinity" label="Affinity groups" optional :error="errors.affinity_group_ids" tooltip="Keep the machines apart on different hosts, or together on one.">
              <div id="asg-affinity" class="flex flex-col gap-2">
                <label v-for="a in affinityHere" :key="a.id" class="flex items-center gap-2 text-sm"><Checkbox :model-value="form.affinity.includes(a.id)" @update:model-value="(v) => (form.affinity = toggle(form.affinity, a.id, v === true))" />{{ a.name }} <span class="text-muted-foreground">({{ a.type_label }})</span></label>
                <p v-if="!affinityHere.length" class="text-sm text-muted-foreground">No affinity groups in this zone.</p>
              </div>
            </FormField>
            <FormField id="asg-userdata" label="User data" optional :error="errors.user_data" hint="Manual: written here, up to 32 KB. Stored user data isn't available yet."
              tooltip="Optional data sent to each machine after a successful deployment, read by cloud-init on first boot (for example a #cloud-config or a shell script). We base64-encode it.">
              <Textarea id="asg-userdata" v-model="form.userData" rows="6" class="font-mono text-[13px]" placeholder="#cloud-config&#10;packages: [nginx]" />
            </FormField>
          </template>
        </section>

        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="10. Name and size" />
          <FormField id="asg-name" label="Name" :error="errors.name" hint="Letters, digits and hyphens.">
            <Input id="asg-name" v-model="form.name" class="h-10 max-w-md font-mono" placeholder="web" autocomplete="off" spellcheck="false" :aria-invalid="!!errors.name" />
          </FormField>
          <div class="grid gap-3 sm:grid-cols-2">
            <FormField id="asg-expunge" label="Expunge instance grace period (sec)" :error="errors.expunge_grace_seconds" tooltip="The time allowed for existing connections to get closed before a VM is expunged.">
              <Input id="asg-expunge" v-model.number="form.expunge" type="number" min="0" max="3600" class="h-10" /></FormField>
            <FormField id="asg-interval" label="Polling interval (sec)" :error="errors.interval_seconds" tooltip="The frequency in which the performance counters are collected.">
              <Input id="asg-interval" v-model.number="form.interval" type="number" min="5" max="3600" class="h-10" /></FormField>
            <FormField id="asg-min" label="Min members" :error="errors.min_members" tooltip="The minimum number of members in the group: the number of instances will be equal to or more than this number.">
              <Input id="asg-min" v-model.number="form.min" type="number" min="1" :max="options.max_members" class="h-10" /></FormField>
            <FormField id="asg-max" label="Max members" :error="errors.max_members" :hint="`Up to ${options.max_members}. Counted against your limits at this number.`"
              tooltip="The maximum number of members in the group: the number of instances will be equal to or less than this number.">
              <Input id="asg-max" v-model.number="form.max" type="number" min="1" :max="options.max_members" class="h-10" /></FormField>
          </div>
          <NoticeBox>Machines are made from the template as it is, and removed when the group shrinks: keep data elsewhere (a database, object storage), not on the machines.</NoticeBox>
        </section>
      </div>

      <aside class="flex flex-col gap-4 rounded-[22px] border bg-card p-6 lg:sticky lg:top-6" aria-label="Summary">
        <h2 class="text-[17px] font-bold">Summary</h2>
        <dl class="flex flex-col gap-2.5 text-sm">
          <TargetProject />
          <div class="flex gap-3"><dt class="text-muted-foreground">Zone</dt><dd class="ml-auto">{{ region?.name ?? '—' }}</dd></div>
          <div class="flex gap-3"><dt class="text-muted-foreground">Template</dt><dd class="ml-auto truncate">{{ image?.name ?? '—' }}</dd></div>
          <div class="flex gap-3"><dt class="text-muted-foreground">Each machine</dt><dd class="ml-auto font-mono">{{ size ? `${size.cpu} vCPU · ${memory(size.memory_mb)}${needsDisk ? ` · ${form.disk} GB` : ''}` : '—' }}</dd></div>
          <div class="flex gap-3"><dt class="text-muted-foreground">Address</dt><dd class="ml-auto font-mono">{{ lb ? `${lb.address}:${lb.public_port}` : '—' }}</dd></div>
          <div class="flex gap-3"><dt class="text-muted-foreground">Machines</dt><dd class="ml-auto font-mono">{{ form.min }}–{{ form.max }}</dd></div>
          <div class="flex gap-3"><dt class="text-muted-foreground">Policies</dt><dd class="ml-auto">{{ policies.filter((p) => p.action === 'ScaleUp').length }} up · {{ policies.filter((p) => p.action === 'ScaleDown').length }} down</dd></div>
        </dl>
        <div class="rounded-2xl bg-muted p-4">
          <p class="text-[13px] text-muted-foreground">An hour, {{ form.min }} to {{ form.max }} machines</p>
          <p class="font-mono text-2xl font-bold">{{ range ? `${formatMoney(range.min, range.currency)} – ${formatMoney(range.max, range.currency)}` : '—' }}</p>
        </div>
        <p class="text-[13px] text-muted-foreground">Plus tax, billed hourly for the machines it runs{{ needsDisk ? ' and their disks' : '' }}. The load balancer is billed as it is now.</p>
        <Button class="h-11" :disabled="busy || !ready || blocked || !form.name.trim() || !form.size || !image || !form.lb" @click="create">{{ busy ? 'Creating…' : 'Create autoscale group' }}</Button>
      </aside>
    </div>
  </div>
</template>
