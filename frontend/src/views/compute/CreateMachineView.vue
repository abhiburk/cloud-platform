<script setup lang="ts">
import { refDebounced } from '@vueuse/core'
import { Server as ServerIcon } from 'lucide-vue-next'
import NotOffered from '@/components/layout/NotOffered.vue'
import NotReadyAlert from '@/components/billing/NotReadyAlert.vue'
import TargetProject from '@/components/projects/TargetProject.vue'
import CountryFlag from '@/components/catalog/CountryFlag.vue'
import { useProjects } from '@/lib/projects'
import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/vue-query'
import { Check, Plus } from 'lucide-vue-next'
import { computed, nextTick, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { toast } from 'vue-sonner'

import AddSshKeyDialog from '@/components/compute/AddSshKeyDialog.vue'
import BillingCycleSwitch from '@/components/compute/BillingCycleSwitch.vue'
import CustomSizePicker from '@/components/compute/CustomSizePicker.vue'
import InstalmentsBox from '@/components/compute/InstalmentsBox.vue'
import CouponField from '@/components/billing/CouponField.vue'
import FormField from '@/components/forms/FormField.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import OsVersionSelect from '@/components/compute/OsVersionSelect.vue'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { Switch } from '@/components/ui/switch'
import AppTile from '@/components/marketplace/AppTile.vue'
import { Checkbox } from '@/components/ui/checkbox'
import { errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { ALL_LIVE, computeApi, imagesApi, networkApi, securityGroupApi, cycleLabel, cycleUnit, memory, unitShort, type BillingCycle, type CyclePrices, type CatalogAddon, type Price, type SshKey, type CustomPlan } from '@/lib/compute'
import { formatMoney, onboardingApi, scrollToTop } from '@/lib/onboarding'
import { useAccountStatus } from '@/lib/billing'
import { quotaAmount, useQuotas } from '@/lib/quotas'
import { useMarketplace } from '@/lib/marketplace'
import { useAuth } from '@/stores/auth'

/**
 * Create a machine (design: Workspace — Create machine). Every price is CloudBill's quote for this organization; the
 * month total is CloudBill's own sum (POST …/machines/estimate), never added up here. Creating needs a ready account.
 */
const auth = useAuth()
const router = useRouter()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
// Room left under the organization's limits, shown before ordering (the order is still checked when sent).
const { data: quotas } = useQuotas(computed(() => auth.organization?.id))
const room = computed(() => (quotas.value?.resources ?? []).filter((r) => ['compute.machines', 'compute.vcpus', 'compute.memory_gb'].includes(r.key) && r.limit !== null)
  .map((r) => ({ key: r.key, label: r.label, text: `${quotaAmount(r.used, r.unit)} of ${quotaAmount(r.limit!, r.unit)}` })))

const { data: catalog, error: catalogError } = useQuery({ queryKey: computed(() => ['catalog', org.value]), queryFn: () => computeApi.catalog(org.value), staleTime: 5 * 60 * 1000 })
const { data: onboarding } = useQuery({ queryKey: computed(() => ['onboarding', org.value]), queryFn: () => onboardingApi.state(org.value) })
const ready = computed(() => onboarding.value?.ready_for_service === true)
const { blocked } = useAccountStatus()   // restricted or suspended: the banner says why

const route = useRoute()
const form = ref({ app: '', region: '', image: '', size: '', key: '', ipv4: true, name: '', cycle: 'hourly' as BillingCycle, paidMonthly: false, network: String(route.query.network ?? '') })
// The machine joins one of the region's networks, or (empty choice) the region's default network, made for it.
// It goes into the project you work in (the default one under "All projects"): that project's networks are offered.
const { target } = useProjects(org)
const projectId = computed(() => target.value?.id ?? '')
// The keys this project's machines can use: the organization's and its own.
const { data: keys } = useQuery({ queryKey: computed(() => ['ssh-keys', org.value, projectId.value]), queryFn: () => computeApi.sshKeys(org.value, projectId.value), enabled: computed(() => !!projectId.value) })
const { data: networks } = useQuery({ queryKey: computed(() => ['networks', org.value, 'live', projectId.value]), queryFn: () => networkApi.networks(org.value, { ...ALL_LIVE, project_id: projectId.value }),
  enabled: computed(() => !!projectId.value) })
const networksHere = computed(() => (networks.value?.data ?? []).filter((n) => n.region.id === form.value.region && ['allocated', 'implemented'].includes(n.status)))
const network = computed(() => networksHere.value.find((n) => n.id === form.value.network))
// Shared networks staff created in the region that this project hasn't joined yet (docs/NETWORKING.md): "shared:<type>".
const sharedHere = computed(() => (catalog.value?.network_offerings ?? []).filter((t) => t.kind === 'shared' && t.region_ids.includes(form.value.region)
  && !networksHere.value.some((n) => n.kind === 'shared' && n.offering.id === t.id)))
const sharedChoice = computed(() => (form.value.network.startsWith('shared:') ? form.value.network.slice(7) : null))
// Security groups, when the chosen network's type has them: the project's groups in the region.
const sgNetwork = computed(() => {
  const typeId = sharedChoice.value ?? network.value?.offering.id
  return !!(catalog.value?.network_offerings ?? []).find((t) => t.id === typeId)?.services.includes('SecurityGroup')
})
const { data: securityGroups } = useQuery({ queryKey: computed(() => ['security-groups', org.value, form.value.region, projectId.value]),
  queryFn: () => securityGroupApi.list(org.value, { region_id: form.value.region, project_id: projectId.value }), enabled: sgNetwork })
const chosenGroups = ref<string[]>([])
watch([() => form.value.region, projectId], () => { chosenGroups.value = [] })
const networkFields = computed(() => ({ network_id: sharedChoice.value ? null : form.value.network || null, shared_network_type_id: sharedChoice.value ?? undefined,
  security_group_ids: sgNetwork.value ? chosenGroups.value : undefined }))
// L2 and shared networks give no public IPv4 from us.
const noPublicIp = computed(() => !!sharedChoice.value || (network.value !== undefined && ['l2', 'shared'].includes(network.value.kind)))
watch(noPublicIp, (off) => { if (off) form.value.ipv4 = false })
watch([networksHere, sharedHere], ([list, shared]) => {
  if (!list.some((n) => n.id === form.value.network) && !shared.some((t) => `shared:${t.id}` === form.value.network)) form.value.network = list.find((n) => n.status === 'implemented')?.id ?? list[0]?.id ?? ''
}, { immediate: true })
const defaultOffering = computed(() => catalog.value?.network_offerings.find((o) => o.kind === 'isolated' && o.region_ids.includes(form.value.region) && (o.free || o.prices[form.value.cycle])))
const imagesHere = computed(() => (catalog.value?.images ?? []).filter((i) => i.regions.some((r) => r.region_id === form.value.region)))
// Plans with a compute offering in the chosen region (docs/ADMIN_PLAN.md S3a).
const sizesHere = computed(() => (catalog.value?.sizes ?? []).filter((s) => s.region_ids.includes(form.value.region)))
watch(() => form.value.region, () => {
  if (!sizesHere.value.some((s) => s.id === form.value.size)) form.value.size = sizesHere.value[0]?.id ?? ''
})
const region = computed(() => catalog.value?.regions.find((r) => r.id === form.value.region))
// The organization's own ready templates and ISOs here, in the project (docs/IMAGES.md), shaped as catalog images ("mine:<id>").
const { data: privateImages } = useQuery({ queryKey: computed(() => ['private-images', org.value, 'all']), queryFn: () => imagesApi.list(org.value) })
const mineHere = computed(() => (privateImages.value?.data ?? []).filter((p) => p.status === 'ready' && p.region_id === form.value.region && (!projectId.value || p.project_id === projectId.value))
  .map((p) => ({ name: `mine:${p.id}`, label: p.name, kind: p.kind, description: p.description, os_family: p.os_family, os_name: p.os_name ?? (p.kind === 'iso' ? 'ISO' : 'Template'), os_version: null,
    icon_url: p.icon_url, min_disk_gb: p.kind === 'iso' ? 10 : 1, licence: null, regions: [{ region_id: p.region_id, image_id: p.id }],
    access: { protocol: (p.os_family === 'windows' ? 'rdp' : 'ssh') as 'ssh' | 'rdp', port: p.os_family === 'windows' ? 3389 : 22, username: p.default_username, password: p.password_enabled,
      password_reset: p.password_enabled, ssh_key: p.ssh_key_method !== 'none', startup_script: p.ssh_key_method !== 'none', os_version: null } })))
const image = computed(() => imagesHere.value.find((i) => i.name === form.value.image) ?? mineHere.value.find((i) => i.name === form.value.image))
// A machine from an ISO is installed from its console: no SSH key or password, an empty boot disk (sizes without a disk).
const isIso = computed(() => mineHere.value.find((i) => i.name === form.value.image)?.kind === 'iso')
// OS family › OS › version (docs/ADMIN_PLAN.md S3c): one card per OS; its versions in a dropdown on the card.
const osGroups = computed(() => {
  const groups: { os: string; family: string; icon: string | null; versions: typeof imagesHere.value }[] = []
  for (const i of imagesHere.value) {
    const group = groups.find((g) => g.os === i.os_name)
    if (group) group.versions.push(i)
    else groups.push({ os: i.os_name, family: i.os_family, icon: i.icon_url, versions: [i] })
  }
  return groups
})
const chosenVersion = ref<Record<string, string>>({})
const pickOs = (g: { os: string; versions: { name: string }[] }) => { form.value.image = chosenVersion.value[g.os] ?? g.versions[0]!.name }
const pickVersion = (os: string, name: unknown) => { chosenVersion.value[os] = String(name); form.value.image = String(name) }
// Add-on codes chosen (docs/ADDONS.md); an app's suggested one is added with it.
const addons = ref<string[]>(route.query.addon ? [String(route.query.addon)] : [])
// Marketplace apps (docs/MARKETPLACE.md): an app picks its image; sizes too small for it and "no public IP" are ruled out.
const { data: apps } = useMarketplace(computed(() => auth.organization?.id))
const imageTab = ref<'os' | 'apps' | 'mine'>(route.query.app ? 'apps' : 'os')
// Tabs: apps when the marketplace has some here; your own images when you have any (docs/IMAGES.md).
const imageTabs = computed(() => [['os', 'Operating systems'] as const, ...(appsHere.value.length ? [['apps', 'Apps'] as const] : []),
  ...((privateImages.value?.data ?? []).some((p) => p.status === 'ready') ? [['mine', 'My images'] as const] : [])])
const appsHere = computed(() => (apps.value ?? []).filter((a) => a.images.some((n) => imagesHere.value.some((i) => i.name === n))))
const app = computed(() => appsHere.value.find((a) => a.slug === form.value.app) ?? null)
const fitsApp = (s: { cpu: number; memory_mb: number; custom?: CustomPlan | null }) => !app.value || ((app.value.requirements.vcpus ?? 0) <= (s.custom?.max_cpu ?? s.cpu) && (app.value.requirements.memory_mb ?? 0) <= (s.custom ? s.custom.max_memory_gb * 1024 : s.memory_mb))
function pickApp(slug: string): void {
  const before = app.value
  form.value.app = slug
  const chosen = appsHere.value.find((a) => a.slug === slug)
  if (!chosen) return
  // The app's suggested add-on comes with it (and goes when another app is picked); the customer can untick it.
  if (before?.addon) addons.value = addons.value.filter((c) => c !== before.addon)
  if (chosen.addon && !addons.value.includes(chosen.addon)) addons.value = [...addons.value, chosen.addon]
  form.value.image = chosen.images.find((n) => imagesHere.value.some((i) => i.name === n)) ?? form.value.image
  if (chosen.requirements.public_ip) form.value.ipv4 = true
  const current = sizesHere.value.find((s) => s.id === form.value.size)
  if (current && !fitsApp(current)) form.value.size = sizesHere.value.find((s) => fitsApp(s) && s.prices[form.value.cycle])?.id ?? form.value.size
}
watch(appsHere, (list) => { if (route.query.app && !form.value.app && list.some((a) => a.slug === route.query.app)) pickApp(String(route.query.app)) }, { immediate: true })
watch(imageTab, (t) => { if (t === 'os') form.value.app = '' })
const size = computed(() => catalog.value?.sizes.find((s) => s.id === form.value.size))
// A custom plan (docs/CUSTOM_COMPUTE.md): the customer's vCPU and memory, sent with the estimate and the order.
const customCpu = ref(2)
const customMemoryGb = ref(4)
const customFields = computed(() => (size.value?.custom ? { cpu: customCpu.value, memory_gb: customMemoryGb.value } : {}))
// What the machine will have: the plan's, or the custom choice.
const machineCpu = computed(() => (size.value?.custom ? customCpu.value : size.value?.cpu ?? 0))
const ipv4 = computed(() => catalog.value?.extras.find((e) => e.code === 'public_ipv4'))
// How one signs in: a password set now and shown once, or an SSH key (the template's settings).
const passwordLogin = computed(() => image.value?.access.password === true && !isIso.value)
const loginUser = computed(() => image.value?.access.username ?? 'root')
const regionImageId = computed(() => image.value?.regions.find((r) => r.region_id === form.value.region)?.image_id)
/** The billing options of the chosen size (CloudBill has a price for each). */
const cycles = computed(() => (catalog.value?.billing_cycles ?? []).filter((c) => size.value?.prices[c.code]))
/** An option's price for the machine's billing choice (CloudBill's; may be monthly on a yearly machine). */
const optionPrice = (prices: CyclePrices | undefined): Price | null => prices?.[form.value.cycle] ?? null
const per = (p: Price) => `${formatMoney(p.amount.amount, p.amount.currency)}/${unitShort(p.unit) ?? p.unit}`

// Sensible first choices, kept valid as the catalog and the region change.
watch(catalog, (c) => {
  if (!c) return
  form.value.region ||= c.regions[0]?.id ?? ''
  form.value.size ||= c.sizes.find((s) => s.region_ids.includes(form.value.region))?.id ?? ''
  if (!ipv4.value) form.value.ipv4 = false
}, { immediate: true })
watch([imagesHere, mineHere], ([list, mine]) => {
  if (!list.some((i) => i.name === form.value.image) && !mine.some((i) => i.name === form.value.image)) form.value.image = list[0]?.name ?? ''
}, { immediate: true })
watch(cycles, (list) => {
  if (list.length && !list.some((c) => c.code === form.value.cycle)) form.value.cycle = list[0]!.code
}, { immediate: true })
watch(keys, (k) => { if (k && !k.some((x) => x.id === form.value.key)) form.value.key = k[0]?.id ?? '' }, { immediate: true })
watch([image, size], ([i, s]) => {
  if (!form.value.name && i && s) form.value.name = `${i.name.split(' ')[0]!.toLowerCase()}-${s.code}-01`
}, { immediate: true })

// Disks are sold apart from CPU and memory: a size without a disk takes a boot disk of the customer's size, plus any
// volumes to create and attach with the machine (docs/COMPUTE_AND_DISK_PRICING.md).
const disk = computed(() => catalog.value?.disk ?? null)
const separateDisk = computed(() => size.value?.disk_gb === 0)
const minBoot = computed(() => Math.max(image.value?.min_disk_gb ?? 10, disk.value?.min_boot_gb ?? 20))
const bootGb = ref(40)
watch(minBoot, (min) => { if (bootGb.value < min) bootGb.value = min }, { immediate: true })
const volumes = ref<number[]>([])
const diskPrice = computed(() => (disk.value ? optionPrice(disk.value.prices) : null))
const diskOrder = computed(() => ({ boot_disk_gb: separateDisk.value ? bootGb.value : null, volumes: volumes.value }))
// Sliders (disk, vCPU, memory) are priced once they settle: a drag would otherwise ask CloudBill for every step.
const live = computed(() => ({ ...diskOrder.value, ...customFields.value }))
const priced = refDebounced(live, 400)
// Still settling: the price shown is the last one (dimmed).
const settling = computed(() => JSON.stringify(priced.value) !== JSON.stringify(live.value))

// Add-ons (docs/ADDONS.md): those for this image's OS with a price for this billing (a year paid monthly takes the monthly one).
const addonCycle = computed<BillingCycle>(() => (form.value.paidMonthly ? 'monthly' : form.value.cycle))
const addonsHere = computed(() => (catalog.value?.addons ?? []).filter((a) => (!a.os_family || a.os_family === image.value?.os_family) && a.prices[addonCycle.value]))
const addonPrice = (a: CatalogAddon) => a.prices[addonCycle.value] ?? null
const addonPer = (a: CatalogAddon) => ({ vcpu: ' per vCPU', gb: ' per GB of boot disk', machine: '' })[a.per]
const chosenAddons = computed(() => addonsHere.value.filter((a) => addons.value.includes(a.code)))
watch(addonsHere, (list) => { addons.value = addons.value.filter((c) => list.some((a) => a.code === c)) })
function toggleAddon(code: string, on: boolean): void {
  addons.value = on ? [...new Set([...addons.value, code])] : addons.value.filter((c) => c !== code)
}

// A coupon code: checked with the estimate (CloudBill), redeemed with the order.
const coupon = ref('')
const couponError = ref('')
const { data: estimate, isFetching: estimating, error: estimateError } = useQuery({
  queryKey: computed(() => ['machine-estimate', org.value, projectId.value, form.value.size, form.value.ipv4, form.value.cycle, form.value.paidMonthly, regionImageId.value, form.value.network, form.value.region, coupon.value, addons.value, priced.value]),
  queryFn: () => computeApi.estimate(org.value, { size_id: form.value.size, ...priced.value, image_id: regionImageId.value, public_ipv4: form.value.ipv4, billing_cycle: form.value.cycle, paid_monthly: form.value.paidMonthly,
    ...networkFields.value, region_id: form.value.region, project_id: projectId.value || undefined, coupon: coupon.value || undefined, addons: chosenAddons.value.map((a) => a.code) }),
  placeholderData: keepPreviousData,
  enabled: computed(() => !!form.value.size && cycles.value.some((c) => c.code === form.value.cycle)),
  staleTime: 5 * 60 * 1000,
  // A refused coupon (or any validation answer) won't change on retry: show it at once.
  retry: (count, e) => !fieldErrors(e) && count < 3,
})

const errors = ref<FieldErrors>({})
const failure = ref('')
const busy = ref(false)
const adding = ref(false)
// A refused code: say why and price the order without it.
watch(estimateError, (e) => { const why = fieldErrors(e)?.coupon; if (why) { couponError.value = why; coupon.value = '' } })
function keyAdded(key: SshKey): void {
  queries.setQueryData(['ssh-keys', org.value, projectId.value], [...(keys.value ?? []), key])
  form.value.key = key.id
}

async function create(): Promise<void> {
  busy.value = true
  errors.value = {}
  failure.value = ''
  try {
    const machine = await computeApi.create(org.value, {
      name: form.value.name.trim(), region_id: form.value.region, image_id: regionImageId.value, size_id: form.value.size, ...customFields.value,
      app_id: app.value?.id ?? null, ssh_key_id: passwordLogin.value || isIso.value ? null : form.value.key || null, public_ipv4: form.value.ipv4, billing_cycle: form.value.cycle, paid_monthly: form.value.paidMonthly,
      ...networkFields.value, project_id: projectId.value || null, ...diskOrder.value, coupon: coupon.value || undefined, addons: chosenAddons.value.map((a) => a.code),
    })
    if (machine.coupon && !machine.coupon.applied) toast.warning('The coupon wasn\'t applied', { description: machine.coupon.message })
    queries.invalidateQueries({ queryKey: ['machines', org.value] })
    queries.invalidateQueries({ queryKey: ['networks', org.value] })
    queries.invalidateQueries({ queryKey: ['billing-balance', org.value] })
    // A Windows password is in this answer only: hand it to the next page in memory, never in the URL or storage.
    // Deployed in the background (its task shows progress): to the list, or to the machine when its one-time password must be shown.
    await router.push(machine.initial_password ? { name: 'virtual-machines.show', params: { virtualMachine: machine.id }, state: { initialPassword: machine.initial_password } } : { name: 'virtual-machines.index' })
  } catch (error) {
    errors.value = fieldErrors(error) ?? {}
    if (errors.value.coupon) { couponError.value = errors.value.coupon; coupon.value = '' }
    failure.value = Object.keys(errors.value).length ? '' : errorMessage(error)
    await nextTick()
    scrollToTop()
  } finally {
    busy.value = false
  }
}
const choice = (on: boolean) => on ? 'border-primary bg-accent ring-1 ring-primary' : 'bg-card hover:bg-muted'
const appNotice = computed(() => {
  const a = app.value
  if (!a) return ''
  const r = a.requirements
  const suggested = a.addon ? addonsHere.value.find((x) => x.code === a.addon && addons.value.includes(x.code)) : undefined
  const needs = [r.vcpus ? `${r.vcpus} vCPU${r.vcpus === 1 ? '' : 's'}` : null, r.memory_mb ? `${Math.round((r.memory_mb / 1024) * 10) / 10} GB of memory` : null,
    r.disk_gb ? `a ${r.disk_gb} GB boot disk` : null, r.public_ip ? 'a public IPv4 address' : null].filter(Boolean)
  return `${a.name} installs on first boot${a.install_minutes ? ` (about ${a.install_minutes} minutes)` : ''}.${needs.length ? ` It needs at least ${needs.join(', ')}: sizes too small are greyed out.` : ''}${suggested ? ` ${suggested.name} is added below; untick it to bring your own.` : ' Any licence it needs is your own.'}`
})
</script>

<template>
  <div class="flex flex-col gap-6">
    <div>
      <h1 class="text-[26px] font-bold tracking-tight">Create a virtual machine</h1>
      <p class="mt-1 text-muted-foreground">Four quick choices. The price on the right updates as you go.</p>
    </div>

    <NotReadyAlert v-if="onboarding && !ready" :state="onboarding" what="machines" />
    <Alert v-if="catalogError" variant="destructive"><AlertDescription>{{ errorMessage(catalogError) }}</AlertDescription></Alert>
    <Alert v-if="failure" variant="destructive"><AlertDescription>{{ failure }}</AlertDescription></Alert>
    <Alert v-if="Object.keys(errors).length" variant="destructive">
      <AlertDescription><ul class="list-disc pl-5"><li v-for="(message, field) in errors" :key="field">{{ message }}</li></ul></AlertDescription>
    </Alert>

    <div v-if="!catalog" class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_340px]"><Skeleton class="h-[600px] rounded-[22px]" /><Skeleton class="h-80 rounded-[22px]" /></div>
    <NotOffered v-else-if="!catalog.regions.length || !catalog.sizes.length" :icon="ServerIcon" title="Machines aren't available yet"
      description="We're getting our regions and plans ready. Ask our team and we'll tell you when you can create your first machine."
      :ask="{ category: 'machines', subject: 'When can we create machines?' }" />

    <div v-else class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_340px]">
      <div class="flex flex-col gap-5">
        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Region" hint="Where your machine runs. Pick the one closest to your users.">
            <span v-if="region" class="rounded-full bg-secondary px-3 py-1.5 text-[13px] font-semibold text-secondary-foreground">✓ <CountryFlag :code="region.country_code" :icon="region.icon_url" size="sm" class="mr-1 inline-block align-[-1px]" />{{ region.name }}</span>
          </SectionHeader>
          <div role="radiogroup" aria-label="Region" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <button v-for="r in catalog.regions" :key="r.id" type="button" role="radio" :aria-checked="form.region === r.id" class="rounded-2xl border p-4 text-left" :class="choice(form.region === r.id)" @click="form.region = r.id">
              <span class="flex items-center gap-2 font-semibold"><CountryFlag :code="r.country_code" :icon="r.icon_url" size="sm" />{{ r.name }}</span>
              <span class="block text-[13px] text-muted-foreground">{{ r.location ?? r.code }}</span>
            </button>
          </div>
        </section>

        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Image" hint="An operating system, or an app installed on first boot.">
            <span v-if="app || image" class="rounded-full bg-secondary px-3 py-1.5 text-[13px] font-semibold text-secondary-foreground">✓ {{ app?.name ?? image?.name }}</span>
          </SectionHeader>
          <div v-if="imageTabs.length > 1" role="tablist" aria-label="Operating system, app or your own image" class="inline-flex self-start rounded-xl bg-muted p-1">
            <button v-for="t in imageTabs" :key="t[0]" type="button" role="tab" :aria-selected="imageTab === t[0]"
              class="rounded-[9px] px-4 py-2 text-sm font-semibold" :class="imageTab === t[0] ? 'bg-card text-foreground shadow-sm' : 'text-muted-foreground'" @click="imageTab = t[0]">{{ t[1] }}</button>
          </div>
          <template v-if="imageTab === 'apps' && appsHere.length">
            <div role="radiogroup" aria-label="App" class="grid gap-2.5 [grid-template-columns:repeat(auto-fill,minmax(220px,1fr))]">
              <button v-for="a in appsHere" :key="a.id" type="button" role="radio" :aria-checked="form.app === a.slug" class="flex items-center gap-3 rounded-2xl border p-3.5 text-left" :class="choice(form.app === a.slug)" @click="pickApp(a.slug)">
                <AppTile :name="a.name" :logo="a.logo_url" size="sm" />
                <span class="min-w-0"><span class="block truncate font-semibold">{{ a.name }}</span><span class="block truncate text-[12.5px] text-muted-foreground">{{ a.images.join(' · ') }}</span></span>
              </button>
            </div>
            <p v-if="app" class="rounded-2xl bg-warning p-3.5 text-[13.5px] text-warning-foreground">{{ appNotice }}</p>
            <p v-else class="text-sm text-muted-foreground">Choose an app: it installs on the machine's first boot. Apps are free; you pay for the machine.</p>
          </template>
          <template v-if="imageTab === 'mine'">
            <p v-if="!mineHere.length" class="text-sm text-muted-foreground">No templates or ISOs of yours in this region and project yet. <RouterLink :to="{ name: 'images.index', params: { kind: 'templates' } }" class="font-semibold text-primary hover:underline">Add one</RouterLink>.</p>
            <div v-else role="radiogroup" aria-label="My images" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
              <button v-for="m in mineHere" :key="m.name" type="button" role="radio" :aria-checked="form.image === m.name" class="flex flex-col gap-1 rounded-2xl border p-4 text-left" :class="choice(form.image === m.name)" @click="form.image = m.name">
                <span class="flex items-center gap-3">
                  <img v-if="m.icon_url" :src="m.icon_url" alt="" class="size-10 shrink-0 rounded-xl object-contain" />
                  <span v-else class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-secondary font-mono text-sm font-bold text-primary">{{ m.label.slice(0, 2) }}</span>
                  <span class="min-w-0"><span class="block font-semibold">{{ m.label }}</span>
                    <span class="block text-[13px] text-muted-foreground">{{ m.kind === 'iso' ? 'ISO · installed from the console' : 'Template' }} · {{ m.os_name }}</span></span>
                </span>
                <span v-if="m.description" class="text-[12px] text-muted-foreground">{{ m.description }}</span>
              </button>
            </div>
          </template>
          <p v-if="imageTab === 'os' && !imagesHere.length" class="text-sm text-muted-foreground">No images are offered in this region yet.</p>
          <div v-if="imageTab === 'os'" role="radiogroup" aria-label="Operating system" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <!-- The whole card picks the OS (one click); its version dropdown picks OS and version at once. -->
            <div
              v-for="g in osGroups"
              :key="g.os"
              role="radio"
              tabindex="0"
              :aria-checked="image?.os_name === g.os"
              :aria-label="g.os"
              class="flex cursor-pointer flex-col gap-3 rounded-2xl border p-4 text-left outline-none focus-visible:ring-2 focus-visible:ring-ring"
              :class="choice(image?.os_name === g.os)"
              @click="pickOs(g)"
              @keydown.enter.prevent="pickOs(g)"
              @keydown.space.prevent="pickOs(g)"
            >
              <span class="flex items-center gap-3">
                <img v-if="g.icon" :src="g.icon" alt="" class="size-10 shrink-0 rounded-xl object-contain" />
                <span v-else class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-secondary font-mono text-sm font-bold text-primary">{{ g.os.slice(0, 2) }}</span>
                <span><span class="block font-semibold">{{ g.os }}</span><span class="block text-[13px] text-muted-foreground capitalize">{{ g.family }}</span></span>
              </span>
              <OsVersionSelect :os="g.os" :versions="g.versions" :active="image?.os_name === g.os"
                :model-value="g.versions.some((v) => v.name === form.image) ? form.image : (chosenVersion[g.os] ?? g.versions[0]!.name)"
                @update:model-value="pickVersion(g.os, $event)" />
            </div>
          </div>
        </section>

        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Size" hint="CPU and memory. Disks are chosen below and can grow later.">
            <span v-if="size" class="rounded-full bg-secondary px-3 py-1.5 text-[13px] font-semibold text-secondary-foreground">✓ {{ size.name }}</span>
          </SectionHeader>
          <div role="radiogroup" aria-label="Size" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <button
              v-for="s in sizesHere"
              :key="s.id"
              type="button"
              role="radio"
              :aria-checked="form.size === s.id"
              :disabled="(!!image && s.disk_gb > 0 && image.min_disk_gb > s.disk_gb) || (isIso && s.disk_gb > 0) || !s.prices[form.cycle] || !fitsApp(s)"
              class="flex flex-col gap-2 rounded-2xl border p-4 text-left disabled:cursor-not-allowed disabled:opacity-50"
              :class="choice(form.size === s.id)"
              @click="form.size = s.id"
            >
              <span class="font-semibold">{{ s.name }}</span>
              <span v-if="s.custom" class="flex gap-3 font-mono text-[13px] text-muted-foreground"><span>{{ s.custom.min_cpu }}–{{ s.custom.max_cpu }} vCPU</span><span>{{ s.custom.min_memory_gb }}–{{ s.custom.max_memory_gb }} GB</span></span>
              <span v-else class="flex gap-3 font-mono text-[13px] text-muted-foreground"><span>{{ s.cpu }} vCPU</span><span>{{ memory(s.memory_mb) }}</span><span v-if="s.disk_gb">{{ s.disk_gb }} GB SSD</span></span>
              <span v-if="s.custom && s.prices[form.cycle]" class="mt-1 text-[13px]"><span class="font-mono font-bold">{{ formatMoney(s.prices[form.cycle]!.amount.amount, s.prices[form.cycle]!.amount.currency) }}</span> per vCPU
                <template v-if="s.custom.memory_prices[form.cycle]">+ <span class="font-mono font-bold">{{ formatMoney(s.custom.memory_prices[form.cycle]!.amount.amount, s.custom.memory_prices[form.cycle]!.amount.currency) }}</span> per GB</template>
                <span class="text-muted-foreground">/{{ unitShort(s.prices[form.cycle]!.unit) }}</span></span>
              <template v-else-if="s.prices[form.cycle]">
                <span class="mt-1"><span class="font-mono text-lg font-bold">{{ formatMoney(s.prices[form.cycle]!.amount.amount, s.prices[form.cycle]!.amount.currency) }}</span><span class="text-sm text-muted-foreground">/{{ unitShort(s.prices[form.cycle]!.unit) }}</span></span>
                <span v-if="form.cycle === 'hourly' && s.prices.hourly?.monthly" class="text-[13px] text-muted-foreground">≈ {{ formatMoney(s.prices.hourly.monthly.amount, s.prices.hourly.monthly.currency) }}/mo</span>
              </template>
              <span v-else class="mt-1 text-[13px] text-muted-foreground">Not offered {{ cycleLabel(form.cycle).toLowerCase() }}</span>
            </button>
          </div>
          <CustomSizePicker v-if="size?.custom" v-model:cpu="customCpu" v-model:memory-gb="customMemoryGb" :plan="size.custom" :vcpu-price="size.prices[form.cycle] ?? null" :cycle="form.cycle" />
        </section>

        <section v-if="disk" class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Disks" :hint="diskPrice ? `SSD block storage, ${per(diskPrice)} per GB. Disks can grow later, never shrink.` : 'SSD block storage.'" />
          <div v-if="separateDisk" class="flex flex-col gap-2">
            <label for="boot-disk" class="text-sm font-medium">Boot disk <span class="font-normal text-muted-foreground">· the operating system's disk, from {{ minBoot }} GB</span></label>
            <div class="flex max-w-xl items-center gap-4">
              <input id="boot-disk-range" v-model.number="bootGb" type="range" :min="minBoot" :max="500" step="10" class="flex-1 accent-primary" aria-label="Boot disk size in GB" />
              <div class="flex items-center gap-2"><Input id="boot-disk" v-model.number="bootGb" type="number" :min="minBoot" :max="disk.max_gb" class="h-10 w-24 font-mono" :aria-invalid="!!errors.boot_disk_gb" /><span class="text-sm text-muted-foreground">GB</span></div>
            </div>
            <p v-if="errors.boot_disk_gb" class="text-sm text-destructive">{{ errors.boot_disk_gb }}</p>
          </div>
          <p v-else class="text-sm text-muted-foreground">This size includes its boot disk ({{ size?.disk_gb }} GB).</p>
          <div class="flex flex-col gap-2">
            <p class="text-sm font-medium">Extra volumes <span class="font-normal text-muted-foreground">· created and attached with the machine; they outlive it</span></p>
            <div v-for="(_, i) in volumes" :key="i" class="flex max-w-xl items-center gap-3">
              <span class="w-28 font-mono text-[13px] text-muted-foreground">/dev/vd{{ 'bcdefg'[i] }}</span>
              <Input :id="`volume-${i}`" v-model.number="volumes[i]" type="number" :min="disk.min_gb" :max="disk.max_gb" step="10" class="h-10 w-28 font-mono" :aria-label="`Volume ${i + 1} size in GB`" />
              <span class="text-sm text-muted-foreground">GB</span>
              <Button variant="danger-outline" type="button" size="sm" class="ml-auto" @click="volumes.splice(i, 1)">Remove</Button>
            </div>
            <p v-if="errors.volumes" class="text-sm text-destructive">{{ errors.volumes }}</p>
            <Button v-if="volumes.length < disk.max_volumes_with_machine" type="button" variant="outline" size="sm" class="self-start" @click="volumes.push(50)"><Plus class="size-4" aria-hidden="true" />Add a volume</Button>
          </div>
        </section>

        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Network" hint="The private network it joins. It reaches the internet through the network's router.">
            <RouterLink :to="{ name: 'networks.create' }" class="text-[13px] font-semibold text-primary hover:underline">New network…</RouterLink>
          </SectionHeader>
          <div role="radiogroup" aria-label="Network" class="grid gap-3 sm:grid-cols-2">
            <button v-for="n in networksHere" :key="n.id" type="button" role="radio" :aria-checked="form.network === n.id" class="flex flex-col gap-1 rounded-2xl border p-4 text-left" :class="form.network === n.id ? 'border-primary bg-accent ring-1 ring-primary' : 'bg-card hover:bg-muted'" @click="form.network = n.id">
              <span class="font-mono font-semibold">{{ n.vpc ? `${n.vpc.name} / ${n.name}` : n.name }}</span>
              <span class="text-[13px] text-muted-foreground">{{ n.cidr ?? 'L2, no range' }} · {{ n.vpc ? 'VPC tier' : n.kind === 'shared' ? 'Shared network' : n.offering.name }} · {{ n.machine_count ?? 0 }} {{ n.machine_count === 1 ? 'machine' : 'machines' }}</span>
              <span v-if="n.status === 'allocated'" class="text-[12px] text-muted-foreground">Not in use yet: its billing starts with this machine.</span>
            </button>
            <button v-for="t in sharedHere" :key="t.id" type="button" role="radio" :aria-checked="form.network === `shared:${t.id}`" class="flex flex-col gap-1 rounded-2xl border p-4 text-left"
              :class="form.network === `shared:${t.id}` ? 'border-primary bg-accent ring-1 ring-primary' : 'bg-card hover:bg-muted'" @click="form.network = `shared:${t.id}`">
              <span class="font-semibold">{{ t.name }}</span>
              <span class="text-[13px] text-muted-foreground">Shared network · free to join</span>
              <span v-if="t.description" class="text-[12px] text-muted-foreground">{{ t.description }}</span>
            </button>
            <button v-if="!networksHere.length" type="button" role="radio" :aria-checked="form.network === ''" class="flex flex-col gap-1 rounded-2xl border p-4 text-left"
              :class="form.network === '' ? 'border-primary bg-accent ring-1 ring-primary' : 'bg-card hover:bg-muted'" @click="form.network = ''">
              <span class="font-mono font-semibold">default-{{ region?.code }}</span>
              <span class="text-[13px] text-muted-foreground">A new network, created with this machine{{ defaultOffering ? ` · ${defaultOffering.name}` : '' }}</span>
              <span v-if="defaultOffering?.prices[form.cycle]" class="text-[12px] text-muted-foreground">{{ per(defaultOffering.prices[form.cycle]!) }}, router and outbound address included</span>
            </button>
          </div>
          <p v-if="errors.network_id" class="text-sm text-destructive">{{ errors.network_id }}</p>
          <div v-if="sgNetwork" class="flex flex-col gap-2">
            <p class="text-sm font-semibold">Security groups <span class="font-normal text-muted-foreground">· none chosen: the cloud's default group</span></p>
            <p v-if="securityGroups && !securityGroups.length" class="text-sm text-muted-foreground">No security groups in this project and region. <RouterLink :to="{ name: 'security-groups.index' }" class="font-semibold text-primary hover:underline">Make one</RouterLink>.</p>
            <div class="grid gap-2 sm:grid-cols-2">
              <label v-for="g in securityGroups ?? []" :key="g.id" class="flex items-start gap-3 rounded-xl border p-3">
                <Checkbox :model-value="chosenGroups.includes(g.id)" class="mt-0.5" @update:model-value="(v) => { chosenGroups = v === true ? [...chosenGroups, g.id] : chosenGroups.filter((x) => x !== g.id) }" />
                <span class="text-sm"><span class="block font-mono font-semibold">{{ g.name }}</span><span class="block text-[13px] text-muted-foreground">{{ g.description ?? `${g.rules.length} rules` }}</span></span>
              </label>
            </div>
            <p v-if="errors.security_group_ids" class="text-sm text-destructive">{{ errors.security_group_ids }}</p>
          </div>
        </section>

        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Access" hint="A public address and how you sign in." />
          <label v-if="ipv4" class="flex items-center gap-4 rounded-2xl border p-4">
            <span class="flex-1">
              <span class="block font-semibold">{{ ipv4.name }}</span>
              <span class="block text-[13px] text-muted-foreground">
                <template v-if="noPublicIp">Not on this network: L2 and shared networks give machines their addresses themselves.</template>
                <template v-else><template v-if="optionPrice(ipv4.prices)">{{ per(optionPrice(ipv4.prices)!) }} · </template>{{ ipv4.description }} Without one, the machine is reachable only on the private network.</template>
              </span>
            </span>
            <Switch v-model="form.ipv4" :disabled="noPublicIp" aria-label="Public IPv4 address" />
          </label>
          <p v-if="isIso" class="rounded-2xl bg-muted p-4 text-sm">It boots from your ISO onto an empty boot disk: open its console to install the operating system and set how you sign in.</p>
          <p v-else-if="passwordLogin" class="rounded-2xl bg-muted p-4 text-sm">You sign in as {{ loginUser }}<template v-if="image?.access.protocol === 'rdp'"> with Remote Desktop</template>. We show the password <strong>once</strong>, right after you create the machine, so keep it somewhere safe.</p>
          <FormField v-else id="ssh-key" label="SSH key" :error="errors.ssh_key_id" :hint="`You sign in as ${loginUser} with this key. No password is set.`">
            <div class="flex flex-wrap gap-2">
              <Select v-model="form.key">
                <SelectTrigger id="ssh-key" class="data-[size=default]:h-10 min-w-64 flex-1" :aria-invalid="!!errors.ssh_key_id"><SelectValue placeholder="Add a key first" /></SelectTrigger>
                <SelectContent empty="No SSH keys yet. Use “Add a new key”."><SelectItem v-for="k in keys ?? []" :key="k.id" :value="k.id">{{ k.name }} ({{ k.type.replace('ssh-', '') }})</SelectItem></SelectContent>
              </Select>
              <Button type="button" variant="outline" class="h-10" @click="adding = true"><Plus class="size-4" aria-hidden="true" />Add a new key</Button>
            </div>
          </FormField>
        </section>

        <section v-if="addonsHere.length" class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Add-ons" hint="Extra services for this machine, billed with it. You can add or remove them later." />
          <p v-if="errors.addons" class="text-sm text-destructive" role="alert">{{ errors.addons }}</p>
          <div class="grid gap-3 sm:grid-cols-2">
            <label v-for="a in addonsHere" :key="a.code" class="flex cursor-pointer items-start gap-3 rounded-2xl border p-4" :class="choice(addons.includes(a.code))">
              <Checkbox :model-value="addons.includes(a.code)" :aria-label="a.name" class="mt-0.5" @update:model-value="(v) => toggleAddon(a.code, v === true)" />
              <span class="min-w-0 flex-1">
                <span class="flex flex-wrap items-baseline justify-between gap-x-3"><span class="font-semibold">{{ a.name }}</span>
                  <span v-if="addonPrice(a)" class="font-mono text-sm">{{ per(addonPrice(a)!) }}<span class="font-sans text-[12.5px] text-muted-foreground">{{ addonPer(a) }}</span></span></span>
                <span v-if="a.description" class="mt-0.5 block text-[13px] text-muted-foreground">{{ a.description }}</span>
                <span v-if="a.delivery === 'staff'" class="mt-1 block text-[12.5px] text-muted-foreground">Our team sets it up after the machine is ready; billed from then.</span>
              </span>
            </label>
          </div>
        </section>

        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Name" hint="Also the machine's hostname." />
          <FormField id="machine-name" label="Name" :error="errors.name" hint="Lowercase letters, numbers and hyphens, like web-prod-01.">
            <Input id="machine-name" v-model="form.name" class="h-10 max-w-md font-mono" autocomplete="off" spellcheck="false" :aria-invalid="!!errors.name" />
          </FormField>
        </section>
      </div>

      <aside class="flex flex-col gap-4 rounded-[22px] border bg-card p-6 lg:sticky lg:top-6" aria-label="Summary">
        <h2 class="text-[17px] font-bold">Summary</h2>
        <BillingCycleSwitch v-model="form.cycle" v-model:paid-monthly="form.paidMonthly" :cycles="cycles" :rules="size?.paid_monthly" />
        <dl class="flex flex-col gap-2.5 text-sm">
          <TargetProject />
          <div class="flex gap-3"><dt class="text-muted-foreground">Region</dt><dd class="ml-auto text-right"><CountryFlag v-if="region" :code="region.country_code" :icon="region.icon_url" size="sm" class="mr-1 inline-block align-[-1px]" />{{ region?.name ?? '—' }}</dd></div>
          <div v-if="app" class="flex gap-3"><dt class="text-muted-foreground">App</dt><dd class="ml-auto text-right font-semibold">{{ app.name }}</dd></div>
          <div class="flex gap-3"><dt class="text-muted-foreground">Image</dt><dd class="ml-auto text-right">{{ image?.name ?? '—' }}</dd></div>
          <div class="flex gap-3">
            <dt class="text-muted-foreground">{{ size?.name ?? 'Size' }}</dt>
            <dd v-if="size?.custom" class="ml-auto text-right font-mono">{{ customCpu }} vCPU · {{ customMemoryGb }} GB<span class="block font-sans text-[12px] text-muted-foreground">priced per vCPU and per GB</span></dd>
            <dd v-else class="ml-auto font-mono">{{ size?.prices[form.cycle] ? per(size.prices[form.cycle]!) : '—' }}</dd>
          </div>
          <div v-if="image?.licence" class="flex gap-3">
            <dt class="text-muted-foreground">{{ image.licence.name }}</dt>
            <dd class="ml-auto text-right font-mono">
              {{ optionPrice(image.licence.prices) ? per(optionPrice(image.licence.prices)!) : '—' }}
              <span v-if="image.licence.per === 'vcpu' && size" class="block font-sans text-[12px] text-muted-foreground">per vCPU × {{ machineCpu }}</span>
            </dd>
          </div>
          <div v-if="separateDisk" class="flex gap-3"><dt class="text-muted-foreground">Boot disk</dt><dd class="ml-auto text-right font-mono">{{ bootGb }} GB
            <span v-if="diskPrice" class="block font-sans text-[12px] text-muted-foreground">{{ per(diskPrice) }} per GB</span></dd></div>
          <div v-if="volumes.length" class="flex gap-3"><dt class="text-muted-foreground">Volumes</dt><dd class="ml-auto text-right font-mono">{{ volumes.map((v) => `${v} GB`).join(' + ') }}</dd></div>
          <div class="flex gap-3"><dt class="text-muted-foreground">Network</dt><dd class="ml-auto text-right font-mono">{{ network?.name ?? `default-${region?.code ?? ''} (new)` }}
            <span v-if="(!network || network.status === 'allocated') && (network ? network.price : defaultOffering?.prices[form.cycle])" class="block font-sans text-[12px] text-muted-foreground">starts billing with this machine</span></dd></div>
          <div v-for="a in chosenAddons" :key="a.code" class="flex gap-3"><dt class="text-muted-foreground">{{ a.name }}</dt><dd class="ml-auto text-right font-mono">{{ addonPrice(a) ? per(addonPrice(a)!) : '—' }}<span v-if="a.per !== 'machine'" class="block font-sans text-[12px] text-muted-foreground">{{ addonPer(a).trim() }}</span></dd></div>
          <div v-if="ipv4 && form.ipv4" class="flex gap-3"><dt class="text-muted-foreground">Public IPv4</dt><dd class="ml-auto font-mono">{{ optionPrice(ipv4.prices) ? per(optionPrice(ipv4.prices)!) : '—' }}</dd></div>
        </dl>
        <InstalmentsBox v-if="form.paidMonthly && estimate?.instalments" :instalments="estimate.instalments" :fetching="estimating || settling" />
        <div v-else class="rounded-2xl bg-muted p-4">
          <p class="text-[13px] text-muted-foreground">{{ form.cycle === 'hourly' ? `About a month (${estimate?.hours ?? 730} h)` : form.cycle === 'monthly' ? 'First month' : 'First year' }}</p>
          <p v-if="estimate?.coupon?.applies && estimate.total && estimate.total_after_coupon" class="font-mono text-[13px] text-muted-foreground line-through">{{ formatMoney(estimate.total.amount, estimate.total.currency) }}</p>
          <p class="font-mono text-2xl font-bold" :class="estimating || settling ? 'opacity-60' : ''">{{ estimate?.coupon?.applies && estimate.total_after_coupon ? formatMoney(estimate.total_after_coupon.amount, estimate.total_after_coupon.currency) : estimate?.total ? formatMoney(estimate.total.amount, estimate.total.currency) : '—' }}</p>
          <p v-if="form.cycle !== 'hourly' && form.cycle !== 'monthly' && ipv4 && form.ipv4 && ipv4.prices[form.cycle]?.unit === 'month'" class="mt-1 text-[13px] text-muted-foreground">Includes the IPv4's first month: it is billed monthly.</p>
        </div>
        <CouponField v-model:code="coupon" v-model:error="couponError" :preview="estimate?.coupon" :checking="estimating" :hourly="form.cycle === 'hourly'" :paid-monthly="form.paidMonthly" />
        <p class="text-[13px] text-muted-foreground">
          Plus tax.
          <template v-if="form.cycle === 'hourly'">{{ onboarding?.payment_model === 'postpaid' ? 'Billed on your monthly invoice.' : 'Charged hourly from your wallet.' }} Stopped machines are still charged; destroy a machine to stop its charges.</template>
          <template v-else>{{ onboarding?.payment_model === 'postpaid' ? 'On your next invoice, in advance.' : 'Charged from your wallet when the machine is ready.' }}</template>
        </p>
        <Alert v-if="estimateError && !estimating && !fieldErrors(estimateError)?.coupon" variant="destructive"><AlertDescription>{{ form.paidMonthly ? 'Paying monthly can\'t be priced right now. Pay upfront or try again later.' : errorMessage(estimateError) }}</AlertDescription></Alert>
        <Alert v-if="estimate?.wallet_covers === false" variant="destructive">
          <AlertDescription>Your wallet doesn't cover the first {{ form.paidMonthly ? 'instalment' : cycleUnit(form.cycle) }}. <RouterLink :to="{ name: 'add-funds' }" class="font-semibold underline">Add funds</RouterLink> or choose hourly billing.</AlertDescription>
        </Alert>
        <Button class="h-11" :disabled="busy || !ready || blocked || !form.size || !form.image || estimate?.wallet_covers === false || (!!estimateError && form.paidMonthly)" @click="create">
          <Check v-if="!busy" class="size-4" aria-hidden="true" />{{ busy ? 'Creating…' : 'Create machine' }}
        </Button>
        <p class="text-center text-[13px] text-muted-foreground">Ready in about a minute.</p>
        <div v-if="room.length" class="border-t pt-3 text-[12.5px] text-muted-foreground">
          <p class="mb-1 flex justify-between"><span class="font-medium text-foreground">In use</span><RouterLink :to="{ name: 'limits' }" class="font-medium text-primary hover:underline">Limits</RouterLink></p>
          <p v-for="r in room" :key="r.key" class="flex justify-between"><span>{{ r.label }}</span><span>{{ r.text }}</span></p>
        </div>
      </aside>
    </div>
    <AddSshKeyDialog v-model:open="adding" :org="org" :project="projectId || null" @added="keyAdded" />
  </div>
</template>
