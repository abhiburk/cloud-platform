<script setup lang="ts">
import { ref } from 'vue'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import PasswordInput from '@/components/forms/PasswordInput.vue'
import PasswordStrength from '@/components/forms/PasswordStrength.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import { Button } from '@/components/ui/button'
import { api, errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'

/** A new password, only with the current one. The strength meter spans the field it measures. */
const passwords = ref({ current_password: '', password: '', password_confirmation: '' })
const errors = ref<FieldErrors>({})
const saving = ref(false)
async function save(): Promise<void> {
  saving.value = true
  errors.value = {}
  try {
    await api.put('/auth/user/password', passwords.value)
    passwords.value = { current_password: '', password: '', password_confirmation: '' }
    toast.success('Password changed')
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
    <SectionHeader title="Password" hint="At least 12 characters, not one found in known leaks." />
    <FormField id="current-password" label="Current password" :error="errors.current_password">
      <PasswordInput id="current-password" v-model="passwords.current_password" autocomplete="current-password" :invalid="!!errors.current_password" class="h-10" />
    </FormField>
    <div class="grid gap-4 sm:grid-cols-2">
      <FormField id="new-password" label="New password" :error="errors.password">
        <div class="flex flex-col gap-2">
          <PasswordInput id="new-password" v-model="passwords.password" autocomplete="new-password" :invalid="!!errors.password" class="h-10" />
          <PasswordStrength id="new-password-rule" :password="passwords.password" />
        </div>
      </FormField>
      <FormField id="confirm-password" label="Repeat the new password" :error="errors.password_confirmation">
        <PasswordInput id="confirm-password" v-model="passwords.password_confirmation" autocomplete="new-password" class="h-10" />
      </FormField>
    </div>
    <Button type="submit" class="h-10 self-start" :disabled="saving || !passwords.current_password || !passwords.password">{{ saving ? 'Changing…' : 'Change password' }}</Button>
  </form>
</template>
