<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import { toast } from 'vue-sonner'

import PhotoField from '@/components/account/PhotoField.vue'
import CountryCombobox from '@/components/forms/CountryCombobox.vue'
import FormField from '@/components/forms/FormField.vue'
import PasswordInput from '@/components/forms/PasswordInput.vue'
import PasswordStrength from '@/components/forms/PasswordStrength.vue'
import PhoneInput from '@/components/forms/PhoneInput.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { api, errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { browserTimeZone, dateTimeText, timeZones } from '@/lib/dates'
import { colorMode } from '@/lib/theme'
import { useAuth } from '@/stores/auth'

/** Your own account (not the organization's): name, sign-in email, password and look. Fortify does the work. */
const auth = useAuth()
const router = useRouter()

const profile = ref({ name: '', email: '' })
watch(() => auth.user, (u) => { profile.value = { name: u?.name ?? '', email: u?.email ?? '' } }, { immediate: true })
const profileChanged = computed(() => profile.value.name.trim() !== auth.user?.name || profile.value.email.trim().toLowerCase() !== auth.user?.email)
const profileErrors = ref<FieldErrors>({})
const savingProfile = ref(false)
async function saveProfile(): Promise<void> {
  savingProfile.value = true
  profileErrors.value = {}
  const emailChanged = profile.value.email.trim().toLowerCase() !== auth.user?.email
  try {
    await api.put('/auth/user/profile-information', { name: profile.value.name.trim(), email: profile.value.email.trim().toLowerCase() })
    await auth.fetchUser()
    if (emailChanged) {
      toast.success('Check your new email', { description: 'We sent a code to confirm it. You sign in with it from now on.' })
      await router.push({ name: 'verify-email' })
    } else {
      toast.success('Saved')
    }
  } catch (e) {
    profileErrors.value = fieldErrors(e) ?? {}
    if (!Object.keys(profileErrors.value).length) toast.error(errorMessage(e))
  } finally {
    savingProfile.value = false
  }
}

// Time zone, country and mobile (our own API); empty time zone = the browser's.
const details = ref({ timezone: '', country_code: 'IN', mobile: null as string | null })
watch(() => auth.user, (u) => { details.value = { timezone: u?.timezone ?? '', country_code: u?.country_code ?? 'IN', mobile: u?.mobile ?? null } }, { immediate: true })
const mobileValid = ref(true)
const zones = timeZones()
const detailsErrors = ref<FieldErrors>({})
const savingDetails = ref(false)
async function saveDetails(): Promise<void> {
  savingDetails.value = true
  detailsErrors.value = {}
  try {
    await api.patch('/api/v1/me', { timezone: details.value.timezone || null, country_code: details.value.country_code, mobile: details.value.mobile || null })
    await auth.fetchUser()
    toast.success('Saved')
  } catch (e) {
    detailsErrors.value = fieldErrors(e) ?? {}
    if (!Object.keys(detailsErrors.value).length) toast.error(errorMessage(e))
  } finally {
    savingDetails.value = false
  }
}

const passwords = ref({ current_password: '', password: '', password_confirmation: '' })
const passwordErrors = ref<FieldErrors>({})
const savingPassword = ref(false)
async function savePassword(): Promise<void> {
  savingPassword.value = true
  passwordErrors.value = {}
  try {
    await api.put('/auth/user/password', passwords.value)
    passwords.value = { current_password: '', password: '', password_confirmation: '' }
    toast.success('Password changed')
  } catch (e) {
    passwordErrors.value = fieldErrors(e) ?? {}
    if (!Object.keys(passwordErrors.value).length) toast.error(errorMessage(e))
  } finally {
    savingPassword.value = false
  }
}
const choice = (on: boolean) => (on ? 'border-primary bg-accent ring-1 ring-primary' : 'bg-card hover:bg-muted')
</script>

<template>
  <div class="flex max-w-3xl flex-col gap-6">
    <div>
      <h1 class="text-[26px] font-bold tracking-tight">Account</h1>
      <p class="mt-1 text-muted-foreground">Your own details. Organization and billing details are under Organization.</p>
    </div>

    <form class="flex flex-col gap-4 rounded-[22px] border bg-card p-6" @submit.prevent="saveProfile">
      <SectionHeader title="Profile" hint="Your name as your team sees it, and the email you sign in with." />
      <PhotoField />
      <FormField id="account-name" label="Full name" :error="profileErrors.name">
        <Input id="account-name" v-model="profile.name" class="h-10 max-w-md" autocomplete="name" :aria-invalid="!!profileErrors.name" />
      </FormField>
      <FormField id="account-email" label="Email" :error="profileErrors.email" hint="Changing it asks you to confirm the new address with a code.">
        <Input id="account-email" v-model="profile.email" type="email" class="h-10 max-w-md" autocomplete="email" :aria-invalid="!!profileErrors.email" />
      </FormField>
      <Button type="submit" class="h-10 self-start" :disabled="savingProfile || !profileChanged || !profile.name.trim() || !profile.email.trim()">{{ savingProfile ? 'Saving…' : 'Save' }}</Button>
    </form>

    <form class="flex flex-col gap-4 rounded-[22px] border bg-card p-6" @submit.prevent="saveDetails">
      <SectionHeader title="Time zone and contact" hint="Dates in the portal use your time zone. Invoices keep the dates printed on them." />
      <FormField id="timezone" label="Time zone" :error="detailsErrors.timezone" :hint="`Now: ${dateTimeText(new Date().toISOString())}`">
        <select id="timezone" v-model="details.timezone" class="h-10 max-w-md rounded-md border bg-background px-3 text-sm">
          <option value="">Automatic — this browser's ({{ browserTimeZone() }})</option>
          <option v-for="z in zones" :key="z" :value="z">{{ z.replace(/_/g, ' ') }}</option>
        </select>
      </FormField>
      <div class="grid max-w-xl gap-4 sm:grid-cols-[200px_minmax(0,1fr)]">
        <FormField id="account-country" label="Country" :error="detailsErrors.country_code">
          <CountryCombobox id="account-country" v-model="details.country_code" :invalid="!!detailsErrors.country_code" />
        </FormField>
        <FormField id="account-mobile" label="Mobile" :optional="details.country_code !== 'IN'" :error="detailsErrors.mobile" hint="For security checks and urgent alerts about your services.">
          <PhoneInput id="account-mobile" v-model="details.mobile" v-model:valid="mobileValid" :default-country="details.country_code" :invalid="!!detailsErrors.mobile" />
        </FormField>
      </div>
      <Button type="submit" class="h-10 self-start" :disabled="savingDetails || !mobileValid">{{ savingDetails ? 'Saving…' : 'Save' }}</Button>
    </form>

    <form class="flex flex-col gap-4 rounded-[22px] border bg-card p-6" @submit.prevent="savePassword">
      <SectionHeader title="Password" hint="At least 12 characters, not one found in known leaks." />
      <FormField id="current-password" label="Current password" :error="passwordErrors.current_password">
        <div class="max-w-md"><PasswordInput id="current-password" v-model="passwords.current_password" autocomplete="current-password" :invalid="!!passwordErrors.current_password" class="h-10" /></div>
      </FormField>
      <FormField id="new-password" label="New password" :error="passwordErrors.password">
        <div class="max-w-md"><PasswordInput id="new-password" v-model="passwords.password" autocomplete="new-password" :invalid="!!passwordErrors.password" class="h-10" /></div>
        <PasswordStrength id="new-password-rule" :password="passwords.password" />
      </FormField>
      <FormField id="confirm-password" label="Repeat the new password" :error="passwordErrors.password_confirmation">
        <div class="max-w-md"><PasswordInput id="confirm-password" v-model="passwords.password_confirmation" autocomplete="new-password" class="h-10" /></div>
      </FormField>
      <Button type="submit" class="h-10 self-start" :disabled="savingPassword || !passwords.current_password || !passwords.password">{{ savingPassword ? 'Changing…' : 'Change password' }}</Button>
    </form>

    <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
      <SectionHeader title="Appearance" hint="Saved in this browser." />
      <div role="radiogroup" aria-label="Theme" class="grid max-w-xl gap-3 sm:grid-cols-3">
        <button v-for="m in ([['light', 'Light'], ['dark', 'Dark'], ['auto', 'Same as my device']] as const)" :key="m[0]" type="button" role="radio" :aria-checked="colorMode === m[0]"
          class="rounded-2xl border p-4 text-left text-sm font-semibold" :class="choice(colorMode === m[0])" @click="colorMode = m[0]">{{ m[1] }}</button>
      </div>
    </section>

    <section class="flex flex-wrap items-center gap-4 rounded-[22px] border bg-card p-6">
      <div class="min-w-64 flex-1"><SectionHeader title="Sign-in and security" hint="Two-step sign-in, passkeys, and where you're signed in." /></div>
      <Button as-child variant="outline" class="h-10"><RouterLink :to="{ name: 'security' }">Manage</RouterLink></Button>
    </section>
  </div>
</template>
