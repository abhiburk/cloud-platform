<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Layers } from 'lucide-vue-next'
import { computed, nextTick, ref, watch } from 'vue'
import { RouterLink, useRouter } from 'vue-router'

import RuleFields from '@/components/autoscale/RuleFields.vue'
import NotReadyAlert from '@/components/billing/NotReadyAlert.vue'
import FormField from '@/components/forms/FormField.vue'
import NoticeBox from '@/components/layout/NoticeBox.vue'
import NotOffered from '@/components/layout/NotOffered.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import TargetProject from '@/components/projects/TargetProject.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { autoscaleApi, type ScaleRule } from '@/lib/autoscale'
import { useAccountStatus } from '@/lib/billing'
import { computeApi, memory } from '@/lib/compute'
import { multiplyAmount } from '@/lib/money'
import { formatMoney, onboardingApi, scrollToTop } from '@/lib/onboarding'
import { useProjects } from '@/lib/projects'
import { startTask } from '@/lib/tasks'
import { useAuth } from '@/stores/auth'

/**
 * Create an autoscale group (docs/MACHINE_AUTOSCALING.md): the network and public IP its load balancer answers on, the
 * machines it makes (plan, image, SSH key), how many (minimum to maximum) and when it grows or shrinks. Each machine is
 * billed hourly as a machine while the group has it.
 */
const auth = useAuth()
const router = useRouter()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
const { data: options } = useQuery({ queryKey: computed(() => ['autoscale-options', org.value]), queryFn: () => autoscaleApi.options(org.value), staleTime: 60_000 })
const { data: onboarding } = useQuery({ queryKey: computed(() => ['onboarding', org.value]), queryFn: () => onboardingApi.state(org.value) })
const ready = computed(() => onboarding.value?.ready_for_service === true)
const { blocked } = useAccountStatus()
const { target } = useProjects(org)
const projectId = computed(() => target.value?.id)
const { data: keys } = useQuery({ queryKey: computed(() => ['ssh-keys', org.value, projectId.value]), queryFn: () => computeApi.sshKeys(org.value, projectId.value) })

const form = ref({ name: '', network: '', ip: '', publicPort: 80, privatePort: 80, algorithm: 'roundrobin' as 'roundrobin' | 'leastconn' | 'source', plan: '', image: '', key: '',
  disk: 30, min: 2, max: 4, up: { metric: 'cpu', threshold: 70, minutes: 3 } as ScaleRule, down: { metric: 'cpu', threshold: 30, minutes: 10 } as ScaleRule })
const network = computed(() => options.value?.networks.find((n) => n.id === form.value.network))
const plans = computed(() => (options.value?.plans ?? []).filter((p) => !network.value || p.region_ids.includes(network.value.region.id)))
const images = computed(() => (options.value?.images ?? []).filter((i) => !network.value || i.region_ids.includes(network.value.region.id)))
const plan = computed(() => plans.value.find((p) => p.id === form.value.plan))
const needsDisk = computed(() => !!plan.value && plan.value.disk_gb <= 0)
watch(options, (o) => {
  form.value.network ||= o?.networks.find((n) => n.public_ips.length)?.id ?? o?.networks[0]?.id ?? ''
  form.value.disk = o?.default_disk_gb ?? 30
}, { immediate: true })
watch(network, (n) => { form.value.ip = n?.public_ips[0]?.id ?? '' }, { immediate: true })
watch(plans, (p) => { if (!p.some((x) => x.id === form.value.plan)) form.value.plan = p[0]?.id ?? '' }, { immediate: true })
watch(images, (i) => { if (!i.some((x) => x.id === form.value.image)) form.value.image = i[0]?.id ?? '' }, { immediate: true })

/** Per hour at the minimum and maximum (the plan's price; disks are extra for plans without one). */
const range = computed(() => {
  const price = plan.value?.price_per_hour
  return price ? { currency: price.currency, min: multiplyAmount(price.amount, form.value.min || 0), max: multiplyAmount(price.amount, form.value.max || 0) } : null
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
    await autoscaleApi.create(org.value, { name: f.name.trim(), project_id: target.value?.id ?? null, network_id: f.network, public_ip_id: f.ip, public_port: f.publicPort,
      private_port: f.privatePort, algorithm: f.algorithm, size_id: f.plan, image_id: f.image, ssh_key_id: f.key || null, boot_disk_gb: needsDisk.value ? f.disk : null,
      min_members: f.min, max_members: f.max, scale_up: f.up, scale_down: f.down })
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
</script>

<template>
  <div class="flex flex-col gap-6">
    <div>
      <h1 class="text-[26px] font-bold tracking-tight">Create an autoscale group</h1>
      <p class="mt-1 text-muted-foreground">Machines behind a load balancer that the cloud adds when they are busy and removes when they are idle, between a minimum and a maximum.</p>
    </div>
    <NotReadyAlert v-if="onboarding && !ready" :state="onboarding" what="autoscale groups" />
    <Alert v-if="failure" variant="destructive"><AlertDescription>{{ failure }}</AlertDescription></Alert>
    <Alert v-if="Object.keys(errors).length" variant="destructive"><AlertDescription><ul class="list-disc pl-5"><li v-for="(message, field) in errors" :key="field">{{ message }}</li></ul></AlertDescription></Alert>

    <div v-if="!options" class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_340px]"><Skeleton class="h-96 rounded-[22px]" /><Skeleton class="h-72 rounded-[22px]" /></div>
    <NotOffered v-else-if="!options.networks.length" :icon="Layers" title="No network for an autoscale group yet"
      description="An autoscale group runs in an isolated network or VPC tier that is ready, behind a load balancer. Create a network (and a machine in it) first."
      :ask="{ category: 'machines', subject: 'Help with autoscale groups' }" :alternative="{ label: 'Create a network', to: { name: 'networks.create' } }" />
    <div v-else class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_340px]">
      <div class="flex flex-col gap-5">
        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Network and address" hint="The group's load balancer spreads traffic on a public IP across its machines." />
          <FormField id="asg-network" label="Network" :error="errors.network_id">
            <Select v-model="form.network">
              <SelectTrigger id="asg-network" class="h-10 w-full"><SelectValue placeholder="Choose a network" /></SelectTrigger>
              <SelectContent><SelectItem v-for="n in options.networks" :key="n.id" :value="n.id">{{ n.name }} · {{ n.region.name }}</SelectItem></SelectContent>
            </Select>
          </FormField>
          <FormField id="asg-ip" label="Public IP" :error="errors.public_ip_id" hint="An IP of this network without static NAT.">
            <Select v-model="form.ip">
              <SelectTrigger id="asg-ip" class="h-10 w-full"><SelectValue placeholder="Choose an IP" /></SelectTrigger>
              <SelectContent empty="No free IP on this network: acquire one under Public IP addresses."><SelectItem v-for="ip in network?.public_ips ?? []" :key="ip.id" :value="ip.id">{{ ip.address }}</SelectItem></SelectContent>
            </Select>
          </FormField>
          <p v-if="network && !network.public_ips.length" class="text-[13px] text-muted-foreground">
            <RouterLink :to="{ name: 'networks.show', params: { network: network.id } }" class="font-semibold underline">Acquire a public IP</RouterLink> on this network first.</p>
          <div class="grid max-w-lg grid-cols-2 gap-3 sm:grid-cols-3">
            <FormField id="asg-public-port" label="Public port" :error="errors.public_port"><Input id="asg-public-port" v-model.number="form.publicPort" type="number" min="1" max="65535" class="h-10" /></FormField>
            <FormField id="asg-private-port" label="Machines' port" :error="errors.private_port"><Input id="asg-private-port" v-model.number="form.privatePort" type="number" min="1" max="65535" class="h-10" /></FormField>
            <FormField id="asg-algorithm" label="Balancing">
              <Select v-model="form.algorithm">
                <SelectTrigger id="asg-algorithm" class="h-10 w-full"><SelectValue /></SelectTrigger>
                <SelectContent><SelectItem value="roundrobin">Round robin</SelectItem><SelectItem value="leastconn">Least connections</SelectItem><SelectItem value="source">Source IP</SelectItem></SelectContent>
              </Select>
            </FormField>
          </div>
        </section>

        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Machines" hint="Every machine the group makes is the same: this plan and image. Each is billed as a machine while it runs." />
          <p v-if="!plans.length" class="text-sm text-muted-foreground">No fixed plan is available in this network's region.</p>
          <div role="radiogroup" aria-label="Plan" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <button v-for="p in plans" :key="p.id" type="button" role="radio" :aria-checked="form.plan === p.id" class="flex flex-col gap-1 rounded-2xl border p-4 text-left" :class="choice(form.plan === p.id)" @click="form.plan = p.id">
              <span class="font-semibold">{{ p.name }}</span>
              <span class="font-mono text-[13px] text-muted-foreground">{{ p.cpu }} vCPU · {{ memory(p.memory_mb) }}{{ p.disk_gb ? ` · ${p.disk_gb} GB` : '' }}</span>
              <span v-if="p.price_per_hour" class="mt-1"><span class="font-mono font-bold">{{ formatMoney(p.price_per_hour.amount, p.price_per_hour.currency) }}</span><span class="text-[13px] text-muted-foreground">/h per machine</span></span>
            </button>
          </div>
          <FormField id="asg-image" label="Image" :error="errors.image_id" hint="Images with a licence (Windows) aren't available for autoscaling.">
            <Select v-model="form.image">
              <SelectTrigger id="asg-image" class="h-10 w-full"><SelectValue placeholder="Choose an image" /></SelectTrigger>
              <SelectContent><SelectItem v-for="i in images" :key="i.id" :value="i.id">{{ i.name }}</SelectItem></SelectContent>
            </Select>
          </FormField>
          <FormField v-if="needsDisk" id="asg-disk" label="Boot disk per machine (GB)" :error="errors.boot_disk_gb" hint="10 to 1000 GB, billed like volumes.">
            <Input id="asg-disk" v-model.number="form.disk" type="number" min="10" max="1000" class="h-10 max-w-32" />
          </FormField>
          <FormField id="asg-key" label="SSH key" optional :error="errors.ssh_key_id" hint="To sign in to the machines.">
            <Select v-model="form.key">
              <SelectTrigger id="asg-key" class="h-10 w-full"><SelectValue placeholder="No SSH key" /></SelectTrigger>
              <SelectContent empty="No SSH keys yet: add one under SSH key pairs."><SelectItem v-for="k in keys ?? []" :key="k.id" :value="k.id">{{ k.name }} ({{ k.type.replace('ssh-', '') }})</SelectItem></SelectContent>
            </Select>
          </FormField>
          <NoticeBox>Machines are made from the image as it is, and removed when the group shrinks: keep data elsewhere (a database, object storage), not on the machines.</NoticeBox>
        </section>

        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Size and rules" hint="The group starts with its minimum. The rules use the machines' average." />
          <div class="grid max-w-sm grid-cols-2 gap-3">
            <FormField id="asg-min" label="Minimum machines" :error="errors.min_members"><Input id="asg-min" v-model.number="form.min" type="number" min="1" :max="options.max_members" class="h-10" /></FormField>
            <FormField id="asg-max" label="Maximum machines" :error="errors.max_members"><Input id="asg-max" v-model.number="form.max" type="number" min="1" :max="options.max_members" class="h-10" /></FormField>
          </div>
          <RuleFields id="asg-up" v-model="form.up" title="Add a machine when" word="above" :errors="errors" field="scale_up" />
          <RuleFields id="asg-down" v-model="form.down" title="Remove a machine when" word="below" :errors="errors" field="scale_down" />
        </section>

        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Name" />
          <FormField id="asg-name" label="Name" :error="errors.name" hint="Letters, digits and hyphens; it names its load balancer too.">
            <Input id="asg-name" v-model="form.name" class="h-10 max-w-md font-mono" placeholder="web" autocomplete="off" spellcheck="false" :aria-invalid="!!errors.name" />
          </FormField>
        </section>
      </div>

      <aside class="flex flex-col gap-4 rounded-[22px] border bg-card p-6 lg:sticky lg:top-6" aria-label="Summary">
        <h2 class="text-[17px] font-bold">Summary</h2>
        <dl class="flex flex-col gap-2.5 text-sm">
          <TargetProject />
          <div class="flex gap-3"><dt class="text-muted-foreground">Region</dt><dd class="ml-auto">{{ network?.region.name ?? '—' }}</dd></div>
          <div class="flex gap-3"><dt class="text-muted-foreground">Address</dt><dd class="ml-auto font-mono">{{ network?.public_ips.find((i) => i.id === form.ip)?.address ?? '—' }}:{{ form.publicPort }}</dd></div>
          <div class="flex gap-3"><dt class="text-muted-foreground">Each machine</dt><dd class="ml-auto font-mono">{{ plan ? `${plan.cpu} vCPU · ${memory(plan.memory_mb)}` : '—' }}</dd></div>
          <div class="flex gap-3"><dt class="text-muted-foreground">Machines</dt><dd class="ml-auto font-mono">{{ form.min }}–{{ form.max }}</dd></div>
        </dl>
        <div class="rounded-2xl bg-muted p-4">
          <p class="text-[13px] text-muted-foreground">An hour, {{ form.min }} to {{ form.max }} machines</p>
          <p class="font-mono text-2xl font-bold">{{ range ? `${formatMoney(range.min, range.currency)} – ${formatMoney(range.max, range.currency)}` : '—' }}</p>
        </div>
        <p class="text-[13px] text-muted-foreground">Plus tax, billed hourly for the machines it runs{{ needsDisk ? ' and their disks' : '' }}, and its load balancer as any load balancer.</p>
        <Button class="h-11" :disabled="busy || !ready || blocked || !form.name.trim() || !form.plan || !form.image || !form.ip" @click="create">{{ busy ? 'Creating…' : 'Create autoscale group' }}</Button>
      </aside>
    </div>
  </div>
</template>
