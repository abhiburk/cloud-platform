<script setup lang="ts">
import { computed, nextTick, reactive, ref, watch } from 'vue'

import ChoiceCards from '@/components/forms/ChoiceCards.vue'
import CountryCombobox from '@/components/forms/CountryCombobox.vue'
import FormField from '@/components/forms/FormField.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { onboardingApi, scrollToTop, type OnboardingState, type Requirements } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'
import { useSite } from '@/stores/site'

/**
 * Billing details (onboarding step 3). Everything it asks comes from CloudBill's requirements: the country's states,
 * whether they are required, tax ID types with label, format and example, and whether a business must give one.
 * Field errors come back from CloudBill under the same names (customer.legal_name, tax_id.value…).
 */
const auth = useAuth()
const site = useSite()
const props = defineProps<{ org: string; requirements: Requirements; email: string; organizationName: string }>()
const emit = defineEmits<{ done: [OnboardingState]; choices: [type: string | null, model: string | null] }>()

const form = reactive({
  type: 'business' as 'business' | 'individual' | null,
  legal_name: props.organizationName,
  email: props.email,
  // The country they signed up with, else the operator's default, else the first CloudBill offers.
  country: [auth.user?.country_code, site.brand.default_country].find((c) => c && props.requirements.countries.some((x) => x.code === c)) ?? props.requirements.countries[0]?.code ?? '',
  line1: '',
  line2: '',
  city: '',
  subdivision: '',
  region: '',
  postal_code: '',
  tax_type: '',
  tax_value: '',
  currency: '',
  model: (props.requirements.payment_models[0] ?? null) as 'prepaid' | 'postpaid' | null,
})
const errors = ref<FieldErrors>({})
const failure = ref('')
const busy = ref(false)

const country = computed(() => props.requirements.countries.find((c) => c.code === form.country))
const taxTypes = computed(() => country.value?.tax_id_types ?? [])
const taxType = computed(() => taxTypes.value.find((t) => t.type === form.tax_type) ?? taxTypes.value[0])
const taxRequired = computed(() => form.type === 'business' && (country.value?.tax_id_required_for_business ?? false))
const india = computed(() => form.country === 'IN')
const currencies = computed(() => props.requirements.currencies)

// Sensible defaults that follow the country: its first tax ID type, and INR in India when offered.
watch(() => form.country, () => {
  form.subdivision = ''
  form.tax_type = taxTypes.value[0]?.type ?? ''
  form.currency = india.value && currencies.value.includes('INR') ? 'INR' : (currencies.value[0] ?? '')
}, { immediate: true })
watch(() => [form.type, form.model] as const, ([type, model]) => emit('choices', type, model), { immediate: true })

const customerTypes = [
  { value: 'business' as const, title: 'Business', hint: 'Company, LLP or firm' },
  { value: 'individual' as const, title: 'Individual', hint: 'Personal or freelance use' },
]
const models = computed(() => props.requirements.payment_models.map((m) => m === 'prepaid'
  ? { value: m, title: 'Prepaid wallet', hint: 'Top up first; usage comes out of your balance' }
  : { value: m, title: 'Pay later by invoice', hint: 'We invoice you and charge your saved card' }))

const err = (...keys: string[]) => keys.map((k) => errors.value[k]).find(Boolean)

// Every field the server can complain about, in page order: its input's id and a readable name.
const fields: [key: string, id: string, label: string][] = [
  ['customer.type', 'legal-name', 'Customer type'], ['customer.legal_name', 'legal-name', 'Name'], ['customer.email', 'billing-email', 'Invoice email'],
  ['customer.country_code', 'country', 'Country'], ['address.country_code', 'country', 'Country'], ['address.line1', 'line1', 'Address'],
  ['address.line2', 'line2', 'Address line 2'], ['address.city', 'city', 'City'], ['address.postal_code', 'postal', 'PIN / postal code'],
  ['address.subdivision_code', 'state', 'State'], ['address.region', 'region', 'Region'], ['tax_id.type', 'tax-type', 'Tax ID type'],
  ['tax_id.value', 'tax-value', 'Tax ID'], ['tax_id', 'tax-value', 'Tax ID'], ['billing_account.payment_model', 'currency', 'How you pay'],
  ['billing_account.currency', 'currency', 'Currency'],
]
/** "State: Choose the state or province." for each error, including any field this form does not show. */
const problems = computed(() => Object.entries(errors.value).map(([key, message]) => {
  const label = fields.find(([k]) => k === key)?.[2] ?? key.split('.').pop()!.replace(/_/g, ' ')
  return `${label.charAt(0).toUpperCase()}${label.slice(1)}: ${message}`
}))
/** Scroll to the top, where the list of problems is, and put the cursor in the first problem field. */
async function showProblems(): Promise<void> {
  await nextTick()
  scrollToTop()
  const id = fields.find(([key]) => errors.value[key])?.[1]
  document.getElementById(id ?? '')?.focus({ preventScroll: true })
}

async function submit(): Promise<void> {
  busy.value = true
  errors.value = {}
  failure.value = ''
  const taxGiven = form.type === 'business' && form.tax_value.trim() !== ''
  try {
    const state = await onboardingApi.setUp(props.org, {
      customer: { type: form.type, legal_name: form.legal_name.trim(), email: form.email.trim(), country_code: form.country },
      address: {
        line1: form.line1.trim(), line2: form.line2.trim() || null, city: form.city.trim(), postal_code: form.postal_code.trim() || null,
        ...(country.value?.subdivisions.length ? { subdivision_code: form.subdivision || null } : { region: form.region.trim() || null }),
      },
      tax_id: taxGiven ? { type: taxType.value?.type, value: form.tax_value.replace(/\s/g, '').toUpperCase() } : null,
      billing_account: { currency: form.currency, payment_model: form.model },
    })
    emit('done', state)
  } catch (error) {
    errors.value = fieldErrors(error) ?? {}
    if (!Object.keys(errors.value).length) failure.value = errorMessage(error)
    await showProblems()
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <form class="flex flex-col gap-7" novalidate @submit.prevent="submit">
    <div>
      <h1 class="text-2xl font-bold">Billing profile</h1>
      <p class="mt-1.5 text-muted-foreground">These appear on your invoices.<template v-if="india"> Business customers in India add a GSTIN to claim input tax credit.</template></p>
    </div>
    <Alert v-if="failure" variant="destructive"><AlertDescription>{{ failure }}</AlertDescription></Alert>
    <Alert v-if="problems.length" variant="destructive">
      <AlertDescription>
        <p class="font-semibold">Please fix {{ problems.length === 1 ? 'this' : `these ${problems.length}` }} before continuing:</p>
        <ul class="mt-1 list-disc pl-5"><li v-for="p in problems" :key="p">{{ p }}</li></ul>
      </AlertDescription>
    </Alert>

    <section class="flex flex-col gap-3.5">
      <SectionHeader title="Who is paying" hint="Decides what the invoice needs.">
        <span class="rounded-full bg-secondary px-3 py-1.5 text-[13px] font-semibold text-secondary-foreground">✓ {{ form.type === 'business' ? 'Business' : 'Individual' }}</span>
      </SectionHeader>
      <ChoiceCards v-model="form.type" :options="customerTypes" label="Customer type" />
    </section>

    <section class="flex flex-col gap-3.5">
      <SectionHeader title="Name and address" :hint="india ? 'Your state decides CGST + SGST or IGST.' : 'Printed on every invoice.'">
        <span v-if="country" class="rounded-full bg-secondary px-3 py-1.5 text-[13px] font-semibold text-secondary-foreground">✓ {{ country.name }}</span>
      </SectionHeader>
      <div class="grid gap-3.5 sm:grid-cols-2">
        <FormField id="legal-name" :label="form.type === 'individual' ? 'Full name' : 'Legal name'" :error="err('customer.legal_name')" class="sm:col-span-2">
          <Input id="legal-name" v-model="form.legal_name" autocomplete="organization" class="h-10" :aria-invalid="!!err('customer.legal_name')" />
        </FormField>
        <FormField id="billing-email" label="Send invoices to" :error="err('customer.email')" hint="Invoices and receipts are emailed here." class="sm:col-span-2">
          <Input id="billing-email" v-model="form.email" type="email" class="h-10" :aria-invalid="!!err('customer.email')" />
        </FormField>
        <FormField id="country" label="Country" :error="err('customer.country_code', 'address.country_code')" class="sm:col-span-2">
          <CountryCombobox id="country" v-model="form.country" :codes="requirements.countries.map((c) => c.code)" :invalid="!!err('customer.country_code')" />
        </FormField>
        <FormField id="line1" label="Address" :error="err('address.line1')" class="sm:col-span-2">
          <Input id="line1" v-model="form.line1" autocomplete="address-line1" placeholder="Building, street" class="h-10" :aria-invalid="!!err('address.line1')" />
        </FormField>
        <FormField id="line2" label="Address line 2" optional :error="err('address.line2')" class="sm:col-span-2">
          <Input id="line2" v-model="form.line2" autocomplete="address-line2" placeholder="Area, landmark" class="h-10" />
        </FormField>
        <FormField id="city" label="City" :error="err('address.city')">
          <Input id="city" v-model="form.city" autocomplete="address-level2" class="h-10" :aria-invalid="!!err('address.city')" />
        </FormField>
        <FormField id="postal" :label="india ? 'PIN code' : 'Postal code'" :optional="!india" :error="err('address.postal_code')">
          <Input id="postal" v-model="form.postal_code" autocomplete="postal-code" class="h-10 font-mono" :aria-invalid="!!err('address.postal_code')" />
        </FormField>
        <FormField v-if="country?.subdivisions.length" id="state" label="State" :optional="!country.subdivision_required" :error="err('address.subdivision_code')" class="sm:col-span-2">
          <Select v-model="form.subdivision">
            <SelectTrigger id="state" class="data-[size=default]:h-10 w-full" :aria-invalid="!!err('address.subdivision_code')"><SelectValue placeholder="Choose a state" /></SelectTrigger>
            <SelectContent class="max-h-72">
              <SelectItem v-for="s in country.subdivisions" :key="s.code" :value="s.code">{{ s.name }}</SelectItem>
            </SelectContent>
          </Select>
        </FormField>
        <FormField v-else id="region" label="Region" optional :error="err('address.region')" class="sm:col-span-2">
          <Input id="region" v-model="form.region" autocomplete="address-level1" class="h-10" />
        </FormField>
      </div>
    </section>

    <section v-if="form.type === 'business' && taxType" class="flex flex-col gap-3.5">
      <SectionHeader :title="taxType.label" :hint="taxRequired ? 'Required for business customers here.' : 'Optional. Add it to claim input tax credit.'" />
      <div class="grid gap-3.5" :class="taxTypes.length > 1 ? 'sm:grid-cols-[180px_minmax(0,1fr)]' : ''">
        <FormField v-if="taxTypes.length > 1" id="tax-type" label="Type">
          <Select v-model="form.tax_type">
            <SelectTrigger id="tax-type" class="data-[size=default]:h-10 w-full"><SelectValue /></SelectTrigger>
            <SelectContent><SelectItem v-for="t in taxTypes" :key="t.type" :value="t.type">{{ t.label }}</SelectItem></SelectContent>
          </Select>
        </FormField>
        <FormField id="tax-value" :label="taxType.label" :optional="!taxRequired" :error="err('tax_id.value', 'tax_id.type', 'tax_id')" :hint="taxType.format">
          <Input id="tax-value" v-model="form.tax_value" :placeholder="`e.g. ${taxType.example}`" class="h-10 font-mono uppercase" :aria-invalid="!!err('tax_id.value', 'tax_id')" />
        </FormField>
      </div>
    </section>

    <section v-if="models.length > 1 || currencies.length > 1" class="flex flex-col gap-3.5">
      <SectionHeader title="How you pay" hint="You can change this later from Billing.">
        <span v-if="form.model" class="rounded-full bg-secondary px-3 py-1.5 text-[13px] font-semibold text-secondary-foreground">✓ {{ form.model === 'prepaid' ? 'Prepaid wallet' : 'Pay later' }}</span>
      </SectionHeader>
      <ChoiceCards v-if="models.length > 1" v-model="form.model" :options="models" label="Payment model" />
      <p v-if="err('billing_account.payment_model')" class="text-sm font-medium text-destructive">{{ err('billing_account.payment_model') }}</p>
      <FormField v-if="currencies.length > 1" id="currency" label="Currency" :error="err('billing_account.currency')" hint="Invoices and your wallet use this currency. It cannot be changed later.">
        <Select v-model="form.currency">
          <SelectTrigger id="currency" class="data-[size=default]:h-10 w-40"><SelectValue /></SelectTrigger>
          <SelectContent><SelectItem v-for="c in currencies" :key="c" :value="c">{{ c }}</SelectItem></SelectContent>
        </Select>
      </FormField>
    </section>

    <div class="flex justify-end border-t pt-5">
      <Button type="submit" class="h-11 px-6" :disabled="busy">{{ busy ? 'Saving…' : 'Continue' }}</Button>
    </div>
  </form>
</template>
