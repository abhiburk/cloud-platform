<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Building2, Mail, MapPin, ReceiptText } from 'lucide-vue-next'
import { computed, nextTick, reactive, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { toast } from 'vue-sonner'

import BillingContactsCard from '@/components/billing/BillingContactsCard.vue'
import FormField from '@/components/forms/FormField.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { onboardingApi, scrollToTop, type BillingDetails } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'
import { useSite } from '@/stores/site'

/**
 * The billing profile after setup, read from and saved to CloudBill, as tabs like Account settings
 * (/organization/billing-profile/<tab>): Overview (customer type, country, currency, payment model: fixed at setup,
 * "contact support to change"), Name and address, the tax ID (businesses), Billing contacts. Owners and billing members
 * edit; others with billing access read.
 */
const auth = useAuth()
const site = useSite()
const queries = useQueryClient()
const org = computed(() => auth.organization!)
const canEdit = computed(() => auth.can('billing.details'))

const { data: requirements } = useQuery({ queryKey: computed(() => ['billing-requirements', org.value.id]), queryFn: () => onboardingApi.requirements(org.value.id), staleTime: 60 * 60 * 1000 })
const { data: details, error: loadError } = useQuery({ queryKey: computed(() => ['billing-details', org.value.id]), queryFn: () => onboardingApi.details(org.value.id), retry: false })

const form = reactive({ legal_name: '', email: '', line1: '', line2: '', city: '', subdivision: '', region: '', postal_code: '', tax_type: '', tax_value: '' })
function fill(d: BillingDetails): void {
  Object.assign(form, {
    legal_name: d.customer.legal_name ?? '', email: d.customer.email ?? '', line1: d.address?.line1 ?? '', line2: d.address?.line2 ?? '',
    city: d.address?.city ?? '', subdivision: d.address?.subdivision_code ?? '', region: d.address?.region ?? '', postal_code: d.address?.postal_code ?? '',
    tax_type: d.tax_id?.type ?? '', tax_value: d.tax_id?.value ?? '',
  })
}
watch(details, (d) => d && fill(d), { immediate: true })

const country = computed(() => requirements.value?.countries.find((c) => c.code === details.value?.country_code))
const india = computed(() => details.value?.country_code === 'IN')
const business = computed(() => details.value?.customer_type === 'business')
const taxTypes = computed(() => country.value?.tax_id_types ?? [])
const taxType = computed(() => taxTypes.value.find((t) => t.type === form.tax_type) ?? taxTypes.value[0])
const taxRequired = computed(() => business.value && (country.value?.tax_id_required_for_business ?? false))

const errors = ref<FieldErrors>({})
const failure = ref('')
const busy = ref(false)
const err = (...keys: string[]) => keys.map((k) => errors.value[k]).find(Boolean)
const fieldIds: Record<string, string> = {
  'customer.legal_name': 'legal-name', 'customer.email': 'billing-email', 'address.line1': 'line1', 'address.city': 'city',
  'address.postal_code': 'postal', 'address.subdivision_code': 'state', 'tax_id.value': 'tax-value', 'tax_id': 'tax-value',
}

async function save(): Promise<void> {
  busy.value = true
  errors.value = {}
  failure.value = ''
  try {
    const saved = await onboardingApi.updateDetails(org.value.id, {
      customer: { legal_name: form.legal_name.trim(), email: form.email.trim() },
      address: {
        line1: form.line1.trim(), line2: form.line2.trim() || null, city: form.city.trim(), postal_code: form.postal_code.trim() || null,
        ...(country.value?.subdivisions.length ? { subdivision_code: form.subdivision || null } : { region: form.region.trim() || null }),
      },
      tax_id: business.value && form.tax_value.trim() ? { type: taxType.value?.type ?? form.tax_type, value: form.tax_value.replace(/\s/g, '').toUpperCase() } : null,
    })
    queries.setQueryData(['billing-details', org.value.id], saved)
    toast.success('Billing profile saved', { description: 'New invoices use them. Invoices already issued keep the old details.' })
  } catch (error) {
    errors.value = fieldErrors(error) ?? {}
    if (!Object.keys(errors.value).length) failure.value = errorMessage(error)
    // A field on the other form tab: show that tab first.
    const keys = Object.keys(errors.value)
    if (keys.some((k) => k.startsWith('tax_id')) && !keys.some((k) => !k.startsWith('tax_id'))) await router.replace({ params: { tab: 'tax' } })
    else if (keys.length && !keys.some((k) => k.startsWith('tax_id'))) await router.replace({ params: { tab: 'address' } })
    await nextTick()
    scrollToTop()
    document.getElementById(Object.keys(errors.value).map((k) => fieldIds[k]).find(Boolean) ?? '')?.focus({ preventScroll: true })
  } finally {
    busy.value = false
  }
}

const route = useRoute()
const router = useRouter()
const tabs = computed(() => [
  { key: 'overview', label: 'Overview', icon: Building2 },
  { key: 'address', label: 'Name and address', icon: MapPin },
  ...(business.value && taxType.value ? [{ key: 'tax', label: taxType.value.label, icon: ReceiptText }] : []),
  { key: 'contacts', label: 'Billing contacts', icon: Mail },
])
const tab = computed(() => tabs.value.find((t) => t.key === route.params.tab)?.key ?? 'overview')

const label = (model: string | null) => (model === 'prepaid' ? 'Prepaid wallet' : model === 'postpaid' ? 'Pay later by invoice' : '—')
</script>

<template>
  <div class="flex flex-col gap-6">
    <div>
      <h1 class="text-[26px] font-bold tracking-tight">Billing profile</h1>
      <p class="mt-1 text-muted-foreground">Who you are on invoices and who gets them. Changes apply to new invoices; ones already issued stay as they are.</p>
    </div>

    <Alert v-if="loadError" variant="destructive"><AlertDescription>{{ errorMessage(loadError) }}</AlertDescription></Alert>
    <div v-else-if="!details || !requirements" class="flex flex-col gap-4" aria-busy="true"><Skeleton class="h-24 w-full" /><Skeleton class="h-72 w-full" /></div>

    <div v-else class="grid items-start gap-6 md:grid-cols-[220px_minmax(0,1fr)]">
      <nav aria-label="Billing profile" class="-mx-1 flex gap-1 overflow-x-auto px-1 pb-1 md:sticky md:top-6 md:flex-col md:overflow-visible md:pb-0">
        <RouterLink v-for="t in tabs" :key="t.key" :to="{ name: 'billing-profile', params: { tab: t.key === 'overview' ? undefined : t.key } }" :aria-current="tab === t.key ? 'page' : undefined"
          class="flex shrink-0 items-center gap-2.5 rounded-xl px-3 py-2.5 text-sm font-medium whitespace-nowrap"
          :class="tab === t.key ? 'bg-accent text-accent-foreground' : 'text-muted-foreground hover:bg-muted hover:text-foreground'">
          <component :is="t.icon" class="size-4" aria-hidden="true" />{{ t.label }}
        </RouterLink>
      </nav>

      <section v-if="tab === 'overview'" class="flex flex-col gap-5 rounded-[22px] border bg-card p-6">
        <SectionHeader title="Overview" hint="Set when billing was created." />
        <dl class="grid gap-4 sm:grid-cols-2">
          <div><dt class="text-[13px] text-muted-foreground">Account number</dt><dd class="font-mono font-semibold">{{ org.account_number ?? '—' }}</dd></div>
          <div><dt class="text-[13px] text-muted-foreground">Customer type</dt><dd class="font-semibold capitalize">{{ details.customer_type ?? '—' }}</dd></div>
          <div><dt class="text-[13px] text-muted-foreground">Country</dt><dd class="font-semibold">{{ country?.name ?? details.country_code }}</dd></div>
          <div><dt class="text-[13px] text-muted-foreground">Currency</dt><dd class="font-mono font-semibold">{{ details.currency }}</dd></div>
          <div><dt class="text-[13px] text-muted-foreground">How you pay</dt><dd class="font-semibold">{{ label(details.payment_model) }}</dd></div>
          <div><dt class="text-[13px] text-muted-foreground">Name on invoices</dt><dd class="font-semibold">{{ details.customer.legal_name ?? '—' }}</dd></div>
        </dl>
        <p class="text-[13px] text-muted-foreground">
          Quote the account number when you contact us. Customer type, country, currency and how you pay can't be changed here.
          <template v-if="site.brand.support_email">To change them, contact <a :href="`mailto:${site.brand.support_email}`" class="font-semibold text-primary hover:underline">{{ site.brand.support_email }}</a>.</template>
          <template v-else>To change them, contact support.</template>
        </p>
      </section>

      <BillingContactsCard v-else-if="tab === 'contacts'" :fallback-email="details.customer.email" />

      <form v-else class="flex flex-col gap-6 rounded-[22px] border bg-card p-6" novalidate @submit.prevent="save">
        <Alert v-if="failure" variant="destructive"><AlertDescription>{{ failure }}</AlertDescription></Alert>
        <Alert v-if="Object.keys(errors).length" variant="destructive"><AlertDescription>Please check the highlighted fields. Nothing was changed.</AlertDescription></Alert>
        <Alert v-if="!canEdit"><AlertDescription>Only the organization's owner or a billing member can change the billing profile.</AlertDescription></Alert>

        <fieldset :disabled="!canEdit || busy" class="flex flex-col gap-6">
          <section v-if="tab === 'address'" class="flex flex-col gap-3.5">
            <SectionHeader title="Name and address" :hint="india ? 'Printed on every invoice. Your state decides CGST + SGST or IGST.' : 'Printed on every invoice.'" />
            <div class="grid gap-3.5 sm:grid-cols-2">
              <FormField id="legal-name" :label="business ? 'Legal name' : 'Full name'" :error="err('customer.legal_name')" class="sm:col-span-2">
                <Input id="legal-name" v-model="form.legal_name" autocomplete="organization" class="h-10" :aria-invalid="!!err('customer.legal_name')" />
              </FormField>
              <FormField id="billing-email" label="Billing email" :error="err('customer.email')" hint="The organization's email on invoices. Billing emails go to the billing contacts (to this address only when there are none)." class="sm:col-span-2">
                <Input id="billing-email" v-model="form.email" type="email" class="h-10" :aria-invalid="!!err('customer.email')" />
              </FormField>
              <FormField id="line1" label="Address" :error="err('address.line1')" class="sm:col-span-2">
                <Input id="line1" v-model="form.line1" autocomplete="address-line1" class="h-10" :aria-invalid="!!err('address.line1')" />
              </FormField>
              <FormField id="line2" label="Address line 2" optional :error="err('address.line2')" class="sm:col-span-2">
                <Input id="line2" v-model="form.line2" autocomplete="address-line2" class="h-10" />
              </FormField>
              <FormField id="city" label="City" :error="err('address.city')">
                <Input id="city" v-model="form.city" autocomplete="address-level2" class="h-10" :aria-invalid="!!err('address.city')" />
              </FormField>
              <FormField id="postal" :label="india ? 'PIN code' : 'Postal code'" :optional="!india" :error="err('address.postal_code')">
                <Input id="postal" v-model="form.postal_code" autocomplete="postal-code" class="h-10 font-mono" :aria-invalid="!!err('address.postal_code')" />
              </FormField>
              <FormField v-if="country?.subdivisions.length" id="state" label="State" :optional="!country.subdivision_required" :error="err('address.subdivision_code')" class="sm:col-span-2">
                <Select v-model="form.subdivision" :disabled="!canEdit">
                  <SelectTrigger id="state" class="data-[size=default]:h-10 w-full" :aria-invalid="!!err('address.subdivision_code')"><SelectValue placeholder="Choose a state" /></SelectTrigger>
                  <SelectContent class="max-h-72"><SelectItem v-for="s in country.subdivisions" :key="s.code" :value="s.code">{{ s.name }}</SelectItem></SelectContent>
                </Select>
              </FormField>
              <FormField v-else id="region" label="Region" optional :error="err('address.region')" class="sm:col-span-2">
                <Input id="region" v-model="form.region" autocomplete="address-level1" class="h-10" />
              </FormField>
            </div>
          </section>

          <section v-else-if="taxType" class="flex flex-col gap-3.5">
            <SectionHeader :title="taxType.label" :hint="taxRequired ? 'Required for business customers here.' : 'Optional. Add it to claim input tax credit.'" />
            <div class="grid gap-3.5" :class="taxTypes.length > 1 ? 'sm:grid-cols-[180px_minmax(0,1fr)]' : ''">
              <FormField v-if="taxTypes.length > 1" id="tax-type" label="Type">
                <Select v-model="form.tax_type" :disabled="!canEdit">
                  <SelectTrigger id="tax-type" class="data-[size=default]:h-10 w-full"><SelectValue /></SelectTrigger>
                  <SelectContent><SelectItem v-for="t in taxTypes" :key="t.type" :value="t.type">{{ t.label }}</SelectItem></SelectContent>
                </Select>
              </FormField>
              <FormField id="tax-value" :label="taxType.label" :optional="!taxRequired" :error="err('tax_id.value', 'tax_id.type', 'tax_id')" :hint="`${taxType.format}. A changed number is added as a new registration; the old one stays on past invoices.`">
                <Input id="tax-value" v-model="form.tax_value" :placeholder="`e.g. ${taxType.example}`" class="h-10 font-mono uppercase" :aria-invalid="!!err('tax_id.value', 'tax_id')" />
              </FormField>
            </div>
          </section>
        </fieldset>

        <div v-if="canEdit" class="flex justify-end gap-3 border-t pt-5">
          <Button type="button" variant="outline" :disabled="busy" @click="details && fill(details)">Undo changes</Button>
          <Button type="submit" class="px-6" :disabled="busy">{{ busy ? 'Saving…' : 'Save changes' }}</Button>
        </div>
      </form>
    </div>
  </div>
</template>
