<script setup lang="ts">
import { AsYouType, parsePhoneNumberFromString, type CountryCode } from 'libphonenumber-js/min'
import { computed, ref, watch } from 'vue'

import CountryCombobox from '@/components/forms/CountryCombobox.vue'
import { Input } from '@/components/ui/input'

/**
 * Phone number as a dial-code picker plus the national number. Emits the E.164 form (+919820012345) the API expects,
 * or null when empty. The dial code follows `defaultCountry` until the person picks one themselves.
 */
const props = defineProps<{ id: string; defaultCountry: string; invalid?: boolean; describedBy?: string }>()
const phone = defineModel<string | null>({ required: true })
const valid = defineModel<boolean>('valid', { default: true })

const country = ref(props.defaultCountry)
const touchedCountry = ref(false)
const national = ref('')

watch(() => props.defaultCountry, (c) => {
  if (!touchedCountry.value) country.value = c
})
const pickCountry = (c: string) => {
  touchedCountry.value = true
  country.value = c
}

const parsed = computed(() => (national.value.trim() === '' ? null : parsePhoneNumberFromString(national.value, country.value as CountryCode)))
const placeholder = computed(() => (country.value === 'IN' ? '98200 12345' : 'Mobile number'))

watch([parsed, national], () => {
  valid.value = national.value.trim() === '' || (parsed.value?.isValid() ?? false)
  phone.value = national.value.trim() === '' ? null : (parsed.value?.number ?? national.value.replace(/[^\d+]/g, ''))
}, { immediate: true })

function format(event: Event): void {
  const value = (event.target as HTMLInputElement).value
  // Format as the person types (98200 12345); deleting stays natural because only digits are kept.
  national.value = value.length < national.value.length ? value : new AsYouType(country.value as CountryCode).input(value)
}
</script>

<template>
  <div class="grid grid-cols-[112px_minmax(0,1fr)] gap-2">
    <CountryCombobox :model-value="country" dial :invalid="invalid" aria-label="Country calling code" @update:model-value="pickCountry" />
    <Input
      :id="id"
      :model-value="national"
      type="tel"
      inputmode="tel"
      autocomplete="tel-national"
      :placeholder="placeholder"
      :aria-invalid="invalid || !valid || undefined"
      :aria-describedby="describedBy"
      class="h-10 font-mono"
      @input="format"
    />
  </div>
</template>
