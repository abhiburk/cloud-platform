<script setup lang="ts">
import { Boxes } from 'lucide-vue-next'
import NotOffered from '@/components/layout/NotOffered.vue'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, nextTick, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { toast } from 'vue-sonner'

import NotReadyAlert from '@/components/billing/NotReadyAlert.vue'
import CountryFlag from '@/components/catalog/CountryFlag.vue'
import BillingCycleSwitch from '@/components/compute/BillingCycleSwitch.vue'
import FormField from '@/components/forms/FormField.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import TargetProject from '@/components/projects/TargetProject.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { useAccountStatus } from '@/lib/billing'
import { computeApi, unitShort, vpcApi, type BillingCycle } from '@/lib/compute'
import { formatMoney, onboardingApi, scrollToTop } from '@/lib/onboarding'
import { useProjects } from '@/lib/projects'
import { useAuth } from '@/stores/auth'

/** Create a VPC (docs/NETWORKING.md, VPCs): region, VPC type (its price), name and range. Tiers are added once it is ready. */
const auth = useAuth()
const router = useRouter()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
const { data: catalog } = useQuery({ queryKey: computed(() => ['catalog', org.value]), queryFn: () => computeApi.catalog(org.value), staleTime: 5 * 60 * 1000 })
const { data: onboarding } = useQuery({ queryKey: computed(() => ['onboarding', org.value]), queryFn: () => onboardingApi.state(org.value) })
const ready = computed(() => onboarding.value?.ready_for_service === true)
const { blocked } = useAccountStatus()
const { target } = useProjects(org)

const form = ref({ region: '', type: '', name: '', cidr: '', cycle: 'hourly' as BillingCycle, paidMonthly: false })
const allTypes = computed(() => (catalog.value?.network_offerings ?? []).filter((o) => o.kind === 'vpc'))
// Regions where a VPC type is offered.
const regions = computed(() => (catalog.value?.regions ?? []).filter((r) => allTypes.value.some((t) => t.region_ids.includes(r.id))))
watch(regions, (list) => { if (!list.some((r) => r.id === form.value.region)) form.value.region = list[0]?.id ?? '' }, { immediate: true })
const region = computed(() => regions.value.find((r) => r.id === form.value.region))
const typesHere = computed(() => allTypes.value.filter((t) => t.region_ids.includes(form.value.region)))
watch(typesHere, (list) => { if (!list.some((t) => t.id === form.value.type)) form.value.type = list[0]?.id ?? '' }, { immediate: true })
const type = computed(() => typesHere.value.find((t) => t.id === form.value.type))
const cycles = computed(() => (catalog.value?.billing_cycles ?? []).filter((c) => type.value?.prices[c.code]))
watch(cycles, (list) => { if (list.length && !list.some((c) => c.code === form.value.cycle)) form.value.cycle = list[0]!.code })
const price = computed(() => type.value?.prices[form.value.cycle] ?? null)

const errors = ref<FieldErrors>({})
const failure = ref('')
const busy = ref(false)
async function create(): Promise<void> {
  busy.value = true
  errors.value = {}
  failure.value = ''
  try {
    const v = await vpcApi.create(org.value, { name: form.value.name.trim(), region_id: form.value.region, type_id: form.value.type, cidr: form.value.cidr.trim() || null,
      billing_cycle: form.value.cycle, paid_monthly: form.value.paidMonthly, project_id: target.value?.id ?? null })
    queries.invalidateQueries({ queryKey: ['vpcs', org.value] })
    toast.success(`Creating ${v.name}`, { description: 'It is ready in a minute; then add its tiers.' })
    await router.push({ name: 'vpcs.show', params: { vpc: v.id } })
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
      <h1 class="text-[26px] font-bold tracking-tight">Create a VPC</h1>
      <p class="mt-1 text-muted-foreground">A private range in one region with its own router. Split it into tiers (web, app, database) once it is ready.</p>
    </div>
    <NotReadyAlert v-if="onboarding && !ready" :state="onboarding" what="VPCs" />
    <Alert v-if="failure" variant="destructive"><AlertDescription>{{ failure }}</AlertDescription></Alert>
    <Alert v-if="Object.keys(errors).length" variant="destructive"><AlertDescription><ul class="list-disc pl-5"><li v-for="(message, field) in errors" :key="field">{{ message }}</li></ul></AlertDescription></Alert>

    <div v-if="!catalog" class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_340px]"><Skeleton class="h-96 rounded-[22px]" /><Skeleton class="h-72 rounded-[22px]" /></div>
    <NotOffered v-else-if="!allTypes.length || !regions.length" :icon="Boxes" title="VPCs aren't available yet"
      description="We're getting VPCs ready in our regions. Meanwhile, private networks give each group of machines its own range and router."
      :alternative="{ label: 'Create a private network', to: { name: 'networks.create' } }" :ask="{ category: 'network', subject: 'Please enable VPCs for us' }" />
    <div v-else class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_340px]">
      <div class="flex flex-col gap-5">
        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Region" hint="Machines join tiers in their own region." />
          <div role="radiogroup" aria-label="Region" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <button v-for="r in regions" :key="r.id" type="button" role="radio" :aria-checked="form.region === r.id" class="rounded-2xl border p-4 text-left" :class="choice(form.region === r.id)" @click="form.region = r.id">
              <span class="flex items-center gap-2 font-semibold"><CountryFlag :code="r.country_code" :icon="r.icon_url" size="sm" />{{ r.name }}</span><span class="block text-[13px] text-muted-foreground">{{ r.location ?? r.code }}</span>
            </button>
          </div>
        </section>
        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Type" hint="The kind of VPC and its price; tiers inside it are included unless shown otherwise." />
          <div role="radiogroup" aria-label="VPC type" class="grid gap-3 sm:grid-cols-2">
            <button v-for="t in typesHere" :key="t.id" type="button" role="radio" :aria-checked="form.type === t.id" class="flex flex-col gap-2 rounded-2xl border p-4 text-left" :class="choice(form.type === t.id)" @click="form.type = t.id">
              <span class="font-semibold">{{ t.name }}</span>
              <span v-if="t.description" class="text-[13px] text-muted-foreground">{{ t.description }}</span>
              <span v-if="t.prices[form.cycle]" class="mt-1"><span class="font-mono font-bold">{{ formatMoney(t.prices[form.cycle]!.amount.amount, t.prices[form.cycle]!.amount.currency) }}</span><span class="text-[13px] text-muted-foreground">/{{ unitShort(t.prices[form.cycle]!.unit) }}</span></span>
            </button>
          </div>
        </section>
        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Name and range" hint="The VPC's private range; each tier takes a part of it." />
          <FormField id="vpc-name" label="Name" :error="errors.name" hint="Lowercase letters, numbers and hyphens.">
            <Input id="vpc-name" v-model="form.name" class="h-10 max-w-md font-mono" placeholder="prod-vpc" autocomplete="off" spellcheck="false" :aria-invalid="!!errors.name" />
          </FormField>
          <FormField id="vpc-cidr" label="Private range (CIDR)" :error="errors.cidr" hint="Optional: /16 to /24. Leave empty for the next free 10.x.0.0/16.">
            <Input id="vpc-cidr" v-model="form.cidr" class="h-10 max-w-xs font-mono" placeholder="10.10.0.0/16" spellcheck="false" :aria-invalid="!!errors.cidr" />
          </FormField>
        </section>
      </div>

      <aside class="flex flex-col gap-4 rounded-[22px] border bg-card p-6 lg:sticky lg:top-6" aria-label="Summary">
        <h2 class="text-[17px] font-bold">Summary</h2>
        <BillingCycleSwitch v-model="form.cycle" v-model:paid-monthly="form.paidMonthly" :cycles="cycles" :rules="type?.paid_monthly" />
        <dl class="flex flex-col gap-2.5 text-sm">
          <TargetProject />
          <div class="flex gap-3"><dt class="text-muted-foreground">Region</dt><dd class="ml-auto">{{ region?.name ?? '—' }}</dd></div>
          <div class="flex gap-3"><dt class="text-muted-foreground">{{ type?.name ?? 'Type' }}</dt><dd class="ml-auto font-mono">{{ price ? `${formatMoney(price.amount.amount, price.amount.currency)}/${unitShort(price.unit)}` : '—' }}</dd></div>
          <div class="flex gap-3"><dt class="text-muted-foreground">Range</dt><dd class="ml-auto font-mono">{{ form.cidr || 'next free /16' }}</dd></div>
        </dl>
        <p class="text-[13px] text-muted-foreground">Plus tax. Billed from when the VPC is ready, until you delete it.</p>
        <Button class="h-11" :disabled="busy || !ready || blocked || !form.name.trim() || !form.region || !form.type" @click="create">{{ busy ? 'Creating…' : 'Create VPC' }}</Button>
      </aside>
    </div>
  </div>
</template>
