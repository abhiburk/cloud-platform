<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { toast } from 'vue-sonner'

import PhotoField from '@/components/account/PhotoField.vue'
import CountryCombobox from '@/components/forms/CountryCombobox.vue'
import FormField from '@/components/forms/FormField.vue'
import PhoneInput from '@/components/forms/PhoneInput.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { api, errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { useAuth } from '@/stores/auth'

/** Photo, name, sign-in email (a new one is confirmed with a code), country and mobile. */
const auth = useAuth()
const router = useRouter()
const profile = ref({ name: '', email: '', country_code: 'IN', mobile: null as string | null })
watch(() => auth.user, (u) => {
  profile.value = { name: u?.name ?? '', email: u?.email ?? '', country_code: u?.country_code ?? 'IN', mobile: u?.mobile ?? null }
}, { immediate: true })
const identityChanged = computed(() => profile.value.name.trim() !== auth.user?.name || profile.value.email.trim().toLowerCase() !== auth.user?.email)
const contactChanged = computed(() => profile.value.country_code !== auth.user?.country_code || (profile.value.mobile || null) !== (auth.user?.mobile ?? null))
const mobileValid = ref(true)
const errors = ref<FieldErrors>({})
const saving = ref(false)
async function save(): Promise<void> {
  saving.value = true
  errors.value = {}
  const emailChanged = profile.value.email.trim().toLowerCase() !== auth.user?.email
  try {
    if (contactChanged.value) await api.patch('/api/v1/me', { country_code: profile.value.country_code, mobile: profile.value.mobile || null })
    if (identityChanged.value) await api.put('/auth/user/profile-information', { name: profile.value.name.trim(), email: profile.value.email.trim().toLowerCase() })
    await auth.fetchUser()
    if (emailChanged) {
      toast.success('Check your new email', { description: 'We sent a code to confirm it. You sign in with it from now on.' })
      await router.push({ name: 'verify-email' })
    } else {
      toast.success('Saved')
    }
  } catch (e) {
    errors.value = fieldErrors(e) ?? {}
    if (!Object.keys(errors.value).length) toast.error(errorMessage(e))
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <form class="flex flex-col gap-5 rounded-[22px] border bg-card p-6" @submit.prevent="save">
    <SectionHeader title="Profile" hint="How your team sees you, the email you sign in with, and how we reach you." />
    <PhotoField />
    <div class="grid gap-4 sm:grid-cols-2">
      <FormField id="account-name" label="Full name" :error="errors.name">
        <Input id="account-name" v-model="profile.name" class="h-10" autocomplete="name" :aria-invalid="!!errors.name" />
      </FormField>
      <FormField id="account-email" label="Email" :error="errors.email" hint="Changing it asks you to confirm the new address with a code.">
        <Input id="account-email" v-model="profile.email" type="email" class="h-10" autocomplete="email" :aria-invalid="!!errors.email" />
      </FormField>
      <FormField id="account-country" label="Country" :error="errors.country_code">
        <CountryCombobox id="account-country" v-model="profile.country_code" :invalid="!!errors.country_code" />
      </FormField>
      <FormField id="account-mobile" label="Mobile" :optional="profile.country_code !== 'IN'" :error="errors.mobile" hint="For security checks and urgent alerts about your services.">
        <PhoneInput id="account-mobile" v-model="profile.mobile" v-model:valid="mobileValid" :default-country="profile.country_code" :invalid="!!errors.mobile" />
      </FormField>
    </div>
    <Button type="submit" class="h-10 self-start" :disabled="saving || !mobileValid || (!identityChanged && !contactChanged) || !profile.name.trim() || !profile.email.trim()">{{ saving ? 'Saving…' : 'Save' }}</Button>
  </form>
</template>
