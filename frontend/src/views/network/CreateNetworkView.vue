<script setup lang="ts">
import NoticeBox from '@/components/layout/NoticeBox.vue'
import { Network as NetworkIcon } from 'lucide-vue-next'
import NotOffered from '@/components/layout/NotOffered.vue'
import NotReadyAlert from '@/components/billing/NotReadyAlert.vue'
import TargetProject from '@/components/projects/TargetProject.vue'
import CountryFlag from '@/components/catalog/CountryFlag.vue'
import { useProjects } from '@/lib/projects'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, nextTick, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { toast } from 'vue-sonner'

import BillingCycleSwitch from '@/components/compute/BillingCycleSwitch.vue'
import InstalmentsBox from '@/components/compute/InstalmentsBox.vue'
import CouponField from '@/components/billing/CouponField.vue'
import FormField from '@/components/forms/FormField.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { computeApi, networkApi, serviceLabel, unitShort, type BillingCycle } from '@/lib/compute'
import { formatMoney, onboardingApi, scrollToTop } from '@/lib/onboarding'
import { useAccountStatus } from '@/lib/billing'
import { useAuth } from '@/stores/auth'

/** Create a network: region, type (network offering), name and private range. Prices are CloudBill's quotes. */
const auth = useAuth()
const router = useRouter()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)

const { data: catalog } = useQuery({ queryKey: computed(() => ['catalog', org.value]), queryFn: () => computeApi.catalog(org.value), staleTime: 5 * 60 * 1000 })
const { data: onboarding } = useQuery({ queryKey: computed(() => ['onboarding', org.value]), queryFn: () => onboardingApi.state(org.value) })
const ready = computed(() => onboarding.value?.ready_for_service === true)
const { blocked } = useAccountStatus()   // restricted or suspended: the banner says why

const form = ref({ region: '', offering: '', name: '', cidr: '', cycle: 'hourly' as BillingCycle, paidMonthly: false })
watch(catalog, (c) => {
  form.value.region ||= c?.regions[0]?.id ?? ''
}, { immediate: true })
const region = computed(() => catalog.value?.regions.find((r) => r.id === form.value.region))
// Network types with a network offering in the chosen region (docs/ADMIN_PLAN.md S3e).
const typesHere = computed(() => (catalog.value?.network_offerings ?? []).filter((o) => (o.kind === 'isolated' || o.kind === 'l2') && o.region_ids.includes(form.value.region)))
watch(typesHere, (list) => { if (!list.some((o) => o.id === form.value.offering)) form.value.offering = list[0]?.id ?? '' }, { immediate: true })   // also when the catalog was already loaded
const offering = computed(() => typesHere.value.find((o) => o.id === form.value.offering))
// An L2 network has no range or router: machines are addressed by the customer.
const l2 = computed(() => offering.value?.kind === 'l2')
// A free type has no billing options (and nothing to estimate).
const cycles = computed(() => (offering.value?.free ? [] : (catalog.value?.billing_cycles ?? []).filter((c) => offering.value?.prices[c.code])))
watch(cycles, (list) => { if (list.length && !list.some((c) => c.code === form.value.cycle)) form.value.cycle = list[0]!.code })

// It goes into the project you work in (the default one under "All projects"): names and free ranges are its own.
const { target } = useProjects(org)
const projectId = computed(() => target.value?.id ?? '')
// A coupon code: checked with the estimate (CloudBill), redeemed with the order.
const coupon = ref('')
const couponError = ref('')
const { data: estimate, isFetching, error: estimateError } = useQuery({
  queryKey: computed(() => ['network-estimate', org.value, projectId.value, form.value.offering, form.value.region, form.value.cycle, form.value.paidMonthly, coupon.value]),
  queryFn: () => networkApi.estimate(org.value, form.value.offering, form.value.region, form.value.cycle, projectId.value, form.value.paidMonthly, coupon.value || undefined),
  enabled: computed(() => !!form.value.offering && !!form.value.region),
  // A refused coupon (or any validation answer) won't change on retry: show it at once.
  retry: (count, e) => !fieldErrors(e) && count < 3,
})
// A refused code: say why and price the order without it.
watch(estimateError, (e) => { const why = fieldErrors(e)?.coupon; if (why) { couponError.value = why; coupon.value = '' } })
// A free range in the region, until the customer types their own.
const cidrTouched = ref(false)
watch(estimate, (e) => { if (e && !cidrTouched.value) form.value.cidr = e.suggested_cidr })
const gateway = computed(() => {
  const m = /^(\d+)\.(\d+)\.(\d+)\.(\d+)\/(\d+)$/.exec(form.value.cidr.trim())
  return m ? `${m[1]}.${m[2]}.${m[3]}.${Number(m[4]) + 1}` : '—'
})

const errors = ref<FieldErrors>({})
const failure = ref('')
const busy = ref(false)
async function create(): Promise<void> {
  busy.value = true
  errors.value = {}
  failure.value = ''
  try {
    const n = await networkApi.create(org.value, { name: form.value.name.trim(), region_id: form.value.region, offering_id: form.value.offering, cidr: l2.value ? null : form.value.cidr.trim() || null, billing_cycle: form.value.cycle, paid_monthly: form.value.paidMonthly, project_id: projectId.value || null, coupon: coupon.value || undefined })
    if (n.coupon && !n.coupon.applied) toast.warning('The coupon wasn\'t applied', { description: n.coupon.message })
    queries.invalidateQueries({ queryKey: ['networks', org.value] })
    await router.push({ name: 'networks.index' })   // it is made in the cloud in the background: its task shows when it is ready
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
const choice = (on: boolean) => (on ? 'border-primary bg-accent ring-1 ring-primary' : 'bg-card hover:bg-muted')
</script>

<template>
  <div class="flex flex-col gap-6">
    <div>
      <h1 class="text-[26px] font-bold tracking-tight">Create a network</h1>
      <p class="mt-1 text-muted-foreground">A private network in one region. Machines on it talk to each other privately and reach the internet through its router.</p>
    </div>
    <NotReadyAlert v-if="onboarding && !ready" :state="onboarding" what="networks" />
    <Alert v-if="failure" variant="destructive"><AlertDescription>{{ failure }}</AlertDescription></Alert>
    <Alert v-if="Object.keys(errors).length" variant="destructive"><AlertDescription><ul class="list-disc pl-5"><li v-for="(message, field) in errors" :key="field">{{ message }}</li></ul></AlertDescription></Alert>

    <div v-if="!catalog" class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_340px]"><Skeleton class="h-96 rounded-[22px]" /><Skeleton class="h-72 rounded-[22px]" /></div>
    <NotOffered v-else-if="!catalog.network_offerings.some((o) => o.kind === 'isolated' || o.kind === 'l2')" :icon="NetworkIcon" title="Networks aren't available yet"
      description="Creating your own networks isn't offered right now. Each machine still gets a default network in its region automatically."
      :alternative="{ label: 'Create a machine', to: { name: 'virtual-machines.create' } }" :ask="{ category: 'network', subject: 'Please enable private networks for us' }" />
    <div v-else class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_340px]">
      <div class="flex flex-col gap-5">
        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Region" hint="Machines join networks in their own region.">
            <span v-if="region" class="rounded-full bg-secondary px-3 py-1.5 text-[13px] font-semibold text-secondary-foreground">✓ <CountryFlag :code="region.country_code" :icon="region.icon_url" size="sm" class="mr-1 inline-block align-[-1px]" />{{ region.name }}</span>
          </SectionHeader>
          <div role="radiogroup" aria-label="Region" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <button v-for="r in catalog.regions" :key="r.id" type="button" role="radio" :aria-checked="form.region === r.id" class="rounded-2xl border p-4 text-left" :class="choice(form.region === r.id)" @click="form.region = r.id; cidrTouched = false">
              <span class="flex items-center gap-2 font-semibold"><CountryFlag :code="r.country_code" :icon="r.icon_url" size="sm" />{{ r.name }}</span><span class="block text-[13px] text-muted-foreground">{{ r.location ?? r.code }}</span>
            </button>
          </div>
        </section>
        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Type" hint="What the network's router does for you.">
            <span v-if="offering" class="rounded-full bg-secondary px-3 py-1.5 text-[13px] font-semibold text-secondary-foreground">✓ {{ offering.name }}</span>
          </SectionHeader>
          <div role="radiogroup" aria-label="Network type" class="grid gap-3 sm:grid-cols-2">
            <button v-for="o in typesHere" :key="o.id" type="button" role="radio" :aria-checked="form.offering === o.id" class="flex flex-col gap-2 rounded-2xl border p-4 text-left" :class="choice(form.offering === o.id)" @click="form.offering = o.id">
              <span class="font-semibold">{{ o.name }}</span>
              <span class="text-[13px] text-muted-foreground">{{ o.description }}</span>
              <span v-if="o.kind === 'l2'" class="flex flex-wrap gap-1.5"><span class="rounded-full bg-muted px-2 py-0.5 text-[12px]">L2 · no router or DHCP</span><span class="rounded-full bg-muted px-2 py-0.5 text-[12px]">You set machine addresses</span></span>
              <span v-else class="flex flex-wrap gap-1.5"><span v-for="s in o.services" :key="s" class="rounded-full bg-muted px-2 py-0.5 text-[12px]">{{ serviceLabel[s] ?? s }}</span>
                <span class="rounded-full bg-muted px-2 py-0.5 text-[12px]">Outbound: {{ o.egress_default_allow ? 'allowed' : 'blocked by default' }}</span></span>
              <span v-if="o.free" class="mt-1 font-semibold text-success-foreground">Free</span>
              <span v-else-if="o.prices[form.cycle]" class="mt-1"><span class="font-mono font-bold">{{ formatMoney(o.prices[form.cycle]!.amount.amount, o.prices[form.cycle]!.amount.currency) }}</span><span class="text-[13px] text-muted-foreground">/{{ unitShort(o.prices[form.cycle]!.unit) }} · incl. outbound address</span></span>
            </button>
          </div>
        </section>
        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Name and addresses" hint="The private range machines get their addresses from. Keep the suggestion unless you connect it to other networks." />
          <FormField id="network-name" label="Name" :error="errors.name" hint="Lowercase letters, numbers and hyphens.">
            <Input id="network-name" v-model="form.name" class="h-10 max-w-md font-mono" placeholder="backend-prod" autocomplete="off" spellcheck="false" :aria-invalid="!!errors.name" />
          </FormField>
          <NoticeBox v-if="l2">An L2 network has no range, router or DHCP: give your machines their addresses yourself, and they reach the internet only through another network.</NoticeBox>
          <div v-else class="grid max-w-xl gap-4 sm:grid-cols-2">
            <FormField id="network-cidr" label="Private range (CIDR)" :error="errors.cidr" hint="Private ranges only, /16 to /28.">
              <Input id="network-cidr" v-model="form.cidr" class="h-10 font-mono" spellcheck="false" :aria-invalid="!!errors.cidr" @input="cidrTouched = true" />
            </FormField>
            <div class="flex flex-col gap-1.5 text-sm"><span class="font-medium">Gateway</span><span class="flex h-10 items-center font-mono text-muted-foreground">{{ gateway }} (the router)</span></div>
          </div>
        </section>
      </div>

      <aside class="flex flex-col gap-4 rounded-[22px] border bg-card p-6 lg:sticky lg:top-6" aria-label="Summary">
        <h2 class="text-[17px] font-bold">Summary</h2>
        <BillingCycleSwitch v-if="!offering?.free" v-model="form.cycle" v-model:paid-monthly="form.paidMonthly" :cycles="cycles" :rules="offering?.paid_monthly" />
        <dl class="flex flex-col gap-2.5 text-sm">
          <TargetProject />
          <div class="flex gap-3"><dt class="text-muted-foreground">Region</dt><dd class="ml-auto"><CountryFlag v-if="region" :code="region.country_code" :icon="region.icon_url" size="sm" class="mr-1 inline-block align-[-1px]" />{{ region?.name ?? '—' }}</dd></div>
          <div class="flex gap-3"><dt class="text-muted-foreground">{{ offering?.name ?? 'Type' }}</dt><dd class="ml-auto font-mono">{{ offering?.free ? 'Free' : offering?.prices[form.cycle] ? `${formatMoney(offering.prices[form.cycle]!.amount.amount, offering.prices[form.cycle]!.amount.currency)}/${unitShort(offering.prices[form.cycle]!.unit)}` : '—' }}</dd></div>
          <div class="flex gap-3"><dt class="text-muted-foreground">Range</dt><dd class="ml-auto font-mono">{{ l2 ? 'none (L2)' : form.cidr || '—' }}</dd></div>
        </dl>
        <p v-if="offering?.free" class="rounded-2xl bg-muted p-4 text-sm text-muted-foreground">Networks of this type are free: nothing is billed for them.</p>
        <InstalmentsBox v-else-if="form.paidMonthly && estimate?.instalments" :instalments="estimate.instalments" :fetching="isFetching" />
        <div v-else class="rounded-2xl bg-muted p-4">
          <p class="text-[13px] text-muted-foreground">{{ form.cycle === 'hourly' ? `About a month (${estimate?.hours ?? 730} h)` : form.cycle === 'monthly' ? 'A month' : 'A year' }}</p>
          <p v-if="estimate?.coupon?.applies && estimate.total && estimate.total_after_coupon" class="font-mono text-[13px] text-muted-foreground line-through">{{ formatMoney(estimate.total.amount, estimate.total.currency) }}</p>
          <p class="font-mono text-2xl font-bold" :class="isFetching ? 'opacity-60' : ''">{{ estimate?.coupon?.applies && estimate.total_after_coupon ? formatMoney(estimate.total_after_coupon.amount, estimate.total_after_coupon.currency) : estimate?.total ? formatMoney(estimate.total.amount, estimate.total.currency) : '—' }}</p>
        </div>
        <CouponField v-if="!offering?.free" v-model:code="coupon" v-model:error="couponError" :preview="estimate?.coupon" :checking="isFetching" :hourly="form.cycle === 'hourly'" :paid-monthly="form.paidMonthly" />
        <p v-if="!offering?.free" class="text-[13px] text-muted-foreground">Plus tax. Billing starts with its first machine: an empty network costs nothing.</p>
        <Button class="h-11" :disabled="busy || !ready || blocked || !form.name.trim() || !form.region || !form.offering" @click="create">{{ busy ? 'Creating…' : 'Create network' }}</Button>
      </aside>
    </div>
  </div>
</template>
