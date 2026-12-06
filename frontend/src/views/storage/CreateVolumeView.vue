<script setup lang="ts">
import NoticeBox from '@/components/layout/NoticeBox.vue'
import { refDebounced } from '@vueuse/core'
import NotReadyAlert from '@/components/billing/NotReadyAlert.vue'
import TargetProject from '@/components/projects/TargetProject.vue'
import CountryFlag from '@/components/catalog/CountryFlag.vue'
import { useProjects } from '@/lib/projects'
import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, nextTick, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { toast } from 'vue-sonner'

import BillingCycleSwitch from '@/components/compute/BillingCycleSwitch.vue'
import InstalmentsBox from '@/components/compute/InstalmentsBox.vue'
import CouponField from '@/components/billing/CouponField.vue'
import FormField from '@/components/forms/FormField.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { ALL_LIVE, computeApi, cycleUnit, storageApi, unitShort, type BillingCycle, type Price } from '@/lib/compute'
import { formatMoney, onboardingApi, scrollToTop } from '@/lib/onboarding'
import { useAccountStatus } from '@/lib/billing'
import { useAuth } from '@/stores/auth'

/** Create a volume (optionally attached to a machine once it exists). Prices are CloudBill's quotes. */
const auth = useAuth()
const route = useRoute()
const router = useRouter()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)

const { data: catalog } = useQuery({ queryKey: computed(() => ['catalog', org.value]), queryFn: () => computeApi.catalog(org.value), staleTime: 5 * 60 * 1000 })
// It goes into the project you work in (the default one under "All projects"): only its machines can take the volume.
const { target } = useProjects(org)
const projectId = computed(() => target.value?.id ?? '')
const { data: machines } = useQuery({ queryKey: computed(() => ['machines', org.value, 'live', projectId.value]), queryFn: () => computeApi.machines(org.value, { ...ALL_LIVE, project_id: projectId.value }),
  enabled: computed(() => !!projectId.value) })
const { data: onboarding } = useQuery({ queryKey: computed(() => ['onboarding', org.value]), queryFn: () => onboardingApi.state(org.value) })
const { data: volumes } = useQuery({ queryKey: computed(() => ['volumes', org.value, 'live']), queryFn: () => storageApi.volumes(org.value, { per_page: 1 }) })
const ready = computed(() => onboarding.value?.ready_for_service === true)
const { blocked } = useAccountStatus()   // restricted or suspended: the banner says why

const preselected = typeof route.query.virtual_machine === 'string' ? route.query.virtual_machine : ''
const form = ref({ name: 'data-01', region: '', storageClass: '', plan: '', size: 50, machine: preselected, cycle: 'hourly' as BillingCycle, paidMonthly: false })
watch(machines, (m) => {
  const vm = m?.data.find((x) => x.id === preselected)
  if (vm) { form.value.region = vm.region.id; form.value.name = `${vm.name}-data` }
}, { immediate: true })
watch(catalog, (c) => { form.value.region ||= c?.regions[0]?.id ?? '' }, { immediate: true })
// Storage classes with a disk offering in the chosen region (docs/ADMIN_PLAN.md S3b); the first is the default.
const classesHere = computed(() => (catalog.value?.storage_classes ?? []).filter((c) => c.region_ids.includes(form.value.region)))
const storageClass = computed(() => classesHere.value.find((c) => c.id === form.value.storageClass))
watch(classesHere, (list) => { if (!list.some((c) => c.id === form.value.storageClass)) form.value.storageClass = list[0]?.id ?? '' }, { immediate: true })
// The class's plans here (fixed sizes); '' is a custom size.
const plansHere = computed(() => (storageClass.value?.plans ?? []).filter((p) => p.region_ids.includes(form.value.region)))
const plan = computed(() => plansHere.value.find((p) => p.id === form.value.plan))
watch(plansHere, (list) => { if (!list.some((p) => p.id === form.value.plan)) form.value.plan = '' })
const machinesHere = computed(() => (machines.value?.data ?? []).filter((m) => m.region.id === form.value.region && ['running', 'stopped'].includes(m.status)))
watch(machinesHere, (list) => { if (form.value.machine && !list.some((m) => m.id === form.value.machine)) form.value.machine = '' })

const cycles = computed(() => catalog.value?.billing_cycles ?? [])
const size = computed(() => plan.value?.size_gb ?? Math.round(Number(form.value.size) || 0))
// The size slider is priced once it settles: a drag would otherwise ask CloudBill for every step.
const pricedSize = refDebounced(size, 400)
// A coupon code: checked with the estimate (CloudBill), redeemed with the order.
const coupon = ref('')
const couponError = ref('')
const { data: estimate, isFetching, error: estimateError } = useQuery({
  queryKey: computed(() => ['volume-estimate', org.value, pricedSize.value, form.value.cycle, form.value.paidMonthly, coupon.value, form.value.region, form.value.storageClass]),
  queryFn: () => storageApi.estimate(org.value, pricedSize.value, form.value.cycle, form.value.paidMonthly, coupon.value || undefined,
    form.value.storageClass ? { region_id: form.value.region, storage_class_id: form.value.storageClass } : undefined),
  enabled: computed(() => !!plan.value || (pricedSize.value >= (volumes.value?.limits.min_gb ?? 10) && pricedSize.value <= (volumes.value?.limits.max_gb ?? 2000))),
  placeholderData: keepPreviousData,
  // A refused coupon (or any validation answer) won't change on retry: show it at once.
  retry: (count, e) => !fieldErrors(e) && count < 3,
})

// A refused code: say why and price the order without it.
watch(estimateError, (e) => { const why = fieldErrors(e)?.coupon; if (why) { couponError.value = why; coupon.value = '' } })
// A size's price on the chosen billing (the class's per-GB price from CloudBill), shown on the plan cards.
// Prices as CloudBill quotes them (never multiplied here): per GB, and each ready-made size.
const shown = (p: Price | null | undefined) => (p ? `${formatMoney(p.amount.amount, p.amount.currency)}/${unitShort(p.unit)}` : '')
const perGb = computed(() => shown(estimate.value?.unit_price))
const planPrice = (id: string) => shown(estimate.value?.plan_prices?.[id])
const errors = ref<FieldErrors>({})
const failure = ref('')
const busy = ref(false)
async function create(): Promise<void> {
  busy.value = true
  errors.value = {}
  failure.value = ''
  try {
    const volume = await storageApi.create(org.value, { name: form.value.name.trim(), region_id: form.value.region, storage_class_id: form.value.storageClass || null, ...(plan.value ? { volume_plan_id: plan.value.id } : { size_gb: size.value }), billing_cycle: form.value.cycle, paid_monthly: form.value.paidMonthly, virtual_machine_id: form.value.machine || null, project_id: projectId.value || null, coupon: coupon.value || undefined })
    if (volume.coupon && !volume.coupon.applied) toast.warning('The coupon wasn\'t applied', { description: volume.coupon.message })
    queries.invalidateQueries({ queryKey: ['volumes', org.value] })
    await router.push(preselected ? { name: 'virtual-machines.show', params: { virtualMachine: preselected } } : { name: 'volumes.index' })
  } catch (e) {
    errors.value = fieldErrors(e) ?? {}
    if (errors.value.coupon) { couponError.value = errors.value.coupon; coupon.value = '' }
    failure.value = Object.keys(errors.value).length ? '' : errorMessage(e)
    await nextTick()
    scrollToTop()
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <div>
      <h1 class="text-[26px] font-bold tracking-tight">Create a volume</h1>
      <p class="mt-1 text-muted-foreground">A disk in one region. Attach it to a machine there, now or later.</p>
    </div>
    <NotReadyAlert v-if="onboarding && !ready" :state="onboarding" what="volumes" />
    <Alert v-if="failure" variant="destructive"><AlertDescription>{{ failure }}</AlertDescription></Alert>
    <Alert v-if="Object.keys(errors).length" variant="destructive"><AlertDescription><ul class="list-disc pl-5"><li v-for="(message, field) in errors" :key="field">{{ message }}</li></ul></AlertDescription></Alert>

    <div v-if="!catalog" class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_340px]"><Skeleton class="h-96 rounded-[22px]" /><Skeleton class="h-72 rounded-[22px]" /></div>
    <div v-else class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_340px]">
      <div class="flex flex-col gap-5">
        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Region" hint="A volume can only be attached to machines in its region." />
          <div role="radiogroup" aria-label="Region" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <button v-for="r in catalog.regions" :key="r.id" type="button" role="radio" :aria-checked="form.region === r.id" class="rounded-2xl border p-4 text-left"
              :class="form.region === r.id ? 'border-primary bg-accent ring-1 ring-primary' : 'bg-card hover:bg-muted'" @click="form.region = r.id">
              <span class="flex items-center gap-2 font-semibold"><CountryFlag :code="r.country_code" :icon="r.icon_url" size="sm" />{{ r.name }}</span><span class="block text-[13px] text-muted-foreground">{{ r.location ?? r.code }}</span>
            </button>
          </div>
        </section>
        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Storage plan" hint="The kind of disk. Each is priced per GB." />
          <NoticeBox v-if="!classesHere.length">Volumes aren't available in this region yet. Choose another region, or <RouterLink :to="{ name: 'support.new', query: { category: 'storage', subject: 'Please offer volumes in this region' } }" class="font-semibold text-primary underline underline-offset-2">ask our team</RouterLink>.</NoticeBox>
          <div v-else role="radiogroup" aria-label="Storage plan" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <button v-for="c in classesHere" :key="c.id" type="button" role="radio" :aria-checked="form.storageClass === c.id" class="rounded-2xl border p-4 text-left"
              :class="form.storageClass === c.id ? 'border-primary bg-accent ring-1 ring-primary' : 'bg-card hover:bg-muted'" @click="form.storageClass = c.id">
              <span class="block font-semibold">{{ c.name }}</span>
              <span v-if="c.description" class="block text-[13px] text-muted-foreground">{{ c.description }}</span>
            </button>
          </div>
        </section>
        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Size" :hint="plansHere.length ? 'A ready-made size, or any size.' : `From ${volumes?.limits.min_gb ?? 10} to ${volumes?.limits.max_gb ?? 2000} GB.`" />
          <div v-if="plansHere.length" role="radiogroup" aria-label="Plan" class="grid gap-3 sm:grid-cols-3 xl:grid-cols-4">
            <button v-for="p in plansHere" :key="p.id" type="button" role="radio" :aria-checked="form.plan === p.id" class="rounded-2xl border p-4 text-left"
              :class="form.plan === p.id ? 'border-primary bg-accent ring-1 ring-primary' : 'bg-card hover:bg-muted'" @click="form.plan = p.id">
              <span class="block font-semibold">{{ p.name }}</span>
              <span class="block font-mono text-[13px] text-muted-foreground">{{ p.size_gb }} GB</span>
              <span v-if="planPrice(p.id)" class="mt-1 block font-mono text-[13px] font-semibold">{{ planPrice(p.id) }}</span>
            </button>
            <button type="button" role="radio" :aria-checked="form.plan === ''" class="rounded-2xl border p-4 text-left"
              :class="form.plan === '' ? 'border-primary bg-accent ring-1 ring-primary' : 'bg-card hover:bg-muted'" @click="form.plan = ''">
              <span class="block font-semibold">Custom size</span>
              <span class="block text-[13px] text-muted-foreground">{{ volumes?.limits.min_gb ?? 10 }}–{{ volumes?.limits.max_gb ?? 2000 }} GB</span>
              <span v-if="perGb" class="mt-1 block font-mono text-[13px] font-semibold">{{ perGb }} per GB</span>
            </button>
          </div>
          <p v-if="errors.volume_plan_id" class="text-sm text-destructive">{{ errors.volume_plan_id }}</p>
          <FormField v-if="!plan" id="volume-size" label="Size (GB)" :error="errors.size_gb">
            <div class="flex items-center gap-4">
              <input v-model.number="form.size" type="range" :min="volumes?.limits.min_gb ?? 10" :max="500" step="10" class="flex-1 accent-primary" aria-label="Size in GB" />
              <Input id="volume-size" v-model.number="form.size" type="number" inputmode="numeric" class="h-10 w-28 font-mono" :aria-invalid="!!errors.size_gb" />
            </div>
          </FormField>
        </section>
        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Attach and name" hint="Optional: attach it to a machine as soon as it exists." />
          <FormField id="volume-machine" label="Attach to" :error="errors.virtual_machine_id">
            <Select v-model="form.machine">
              <SelectTrigger id="volume-machine" class="data-[size=default]:h-10 w-full"><SelectValue placeholder="Don't attach yet" /></SelectTrigger>
              <SelectContent empty="No running or stopped machines in this region."><SelectItem v-for="m in machinesHere" :key="m.id" :value="m.id">{{ m.name }}</SelectItem></SelectContent>
            </Select>
          </FormField>
          <FormField id="volume-name" label="Name" :error="errors.name" hint="Lowercase letters, numbers and hyphens.">
            <Input id="volume-name" v-model="form.name" class="h-10 max-w-md font-mono" autocomplete="off" spellcheck="false" :aria-invalid="!!errors.name" />
          </FormField>
        </section>
      </div>

      <aside class="flex flex-col gap-4 rounded-[22px] border bg-card p-6 lg:sticky lg:top-6" aria-label="Summary">
        <h2 class="text-[17px] font-bold">Summary</h2>
        <BillingCycleSwitch v-model="form.cycle" v-model:paid-monthly="form.paidMonthly" :cycles="cycles" :rules="storageClass?.paid_monthly ?? catalog?.disk?.paid_monthly" />
        <dl class="flex flex-col gap-2.5 text-sm">
          <TargetProject />
          <div v-if="storageClass" class="flex gap-3"><dt class="text-muted-foreground">Storage plan</dt><dd class="ml-auto">{{ storageClass.name }}</dd></div>
          <div v-if="plan" class="flex gap-3"><dt class="text-muted-foreground">Plan</dt><dd class="ml-auto">{{ plan.name }}</dd></div>
          <div class="flex gap-3"><dt class="text-muted-foreground">Size</dt><dd class="ml-auto font-mono">{{ size }} GB</dd></div>
          <div class="flex gap-3"><dt class="text-muted-foreground">Per GB</dt><dd class="ml-auto font-mono">{{ estimate?.unit_price ? `${formatMoney(estimate.unit_price.amount.amount, estimate.unit_price.amount.currency)}/${unitShort(estimate.unit_price.unit)}` : '—' }}</dd></div>
        </dl>
        <InstalmentsBox v-if="form.paidMonthly && estimate?.instalments" :instalments="estimate.instalments" :fetching="isFetching || pricedSize !== size" />
        <div v-else class="rounded-2xl bg-muted p-4">
          <p class="text-[13px] text-muted-foreground">{{ form.cycle === 'hourly' ? `About a month (${estimate?.hours ?? 730} h)` : form.cycle === 'monthly' ? 'First month' : 'First year' }}</p>
          <p v-if="estimate?.coupon?.applies && estimate.total && estimate.total_after_coupon" class="font-mono text-[13px] text-muted-foreground line-through">{{ formatMoney(estimate.total.amount, estimate.total.currency) }}</p>
          <p class="font-mono text-2xl font-bold" :class="isFetching || pricedSize !== size ? 'opacity-60' : ''">{{ estimate?.coupon?.applies && estimate.total_after_coupon ? formatMoney(estimate.total_after_coupon.amount, estimate.total_after_coupon.currency) : estimate?.total ? formatMoney(estimate.total.amount, estimate.total.currency) : '—' }}</p>
        </div>
        <CouponField v-model:code="coupon" v-model:error="couponError" :preview="estimate?.coupon" :checking="isFetching" :hourly="form.cycle === 'hourly'" :paid-monthly="form.paidMonthly" />
        <p class="text-[13px] text-muted-foreground">
          Plus tax.
          <template v-if="form.cycle === 'hourly'">{{ onboarding?.payment_model === 'postpaid' ? 'Billed on your monthly invoice.' : 'Charged hourly from your wallet.' }}</template>
          <template v-else>{{ onboarding?.payment_model === 'postpaid' ? 'On your next invoice, in advance.' : 'Charged from your wallet when the volume is ready.' }}</template>
          Billed while the volume exists, attached or not; delete it to stop its charges.
        </p>
        <Alert v-if="estimate?.wallet_covers === false" variant="destructive"><AlertDescription>Your wallet doesn't cover the first {{ form.paidMonthly ? 'instalment' : cycleUnit(form.cycle) }}. <RouterLink :to="{ name: 'add-funds' }" class="font-semibold underline">Add funds</RouterLink> or choose hourly billing.</AlertDescription></Alert>
        <Button class="h-11" :disabled="busy || !ready || blocked || !form.region || !form.storageClass || estimate?.wallet_covers === false || estimate?.offered === false" @click="create">{{ busy ? 'Creating…' : 'Create volume' }}</Button>
      </aside>
    </div>
  </div>
</template>
