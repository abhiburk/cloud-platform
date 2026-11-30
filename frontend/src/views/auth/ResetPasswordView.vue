<script setup lang="ts">
import { ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'

import FormField from '@/components/forms/FormField.vue'
import PasswordInput from '@/components/forms/PasswordInput.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import AuthLayout from '@/layouts/AuthLayout.vue'
import { errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { useAuth } from '@/stores/auth'

const auth = useAuth()
const route = useRoute()
const router = useRouter()
const password = ref('')
const errors = ref<FieldErrors>({})
const failure = ref('')
const busy = ref(false)

async function submit(): Promise<void> {
  busy.value = true
  errors.value = {}
  failure.value = ''
  try {
    await auth.resetPassword({ token: String(route.query.token ?? ''), email: String(route.query.email ?? ''), password: password.value, password_confirmation: password.value })
    await router.push({ name: 'sign-in', query: { reset: '1' } })
  } catch (e) {
    errors.value = fieldErrors(e) ?? {}
    // A used or expired link comes back as an error on `email`.
    failure.value = errors.value.email ?? (Object.keys(errors.value).length ? '' : errorMessage(e))
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <AuthLayout>
    <form class="flex flex-col gap-5" novalidate @submit.prevent="submit">
      <div>
        <h1 class="text-2xl font-bold">Choose a new password</h1>
        <p class="mt-1.5 text-sm text-muted-foreground">For {{ route.query.email }}</p>
      </div>
      <Alert v-if="failure" variant="destructive"><AlertDescription>{{ failure }}</AlertDescription></Alert>
      <FormField id="password" label="New password" :error="errors.password" hint="At least 12 characters.">
        <PasswordInput id="password" v-model="password" autocomplete="new-password" :invalid="!!errors.password" class="h-11" />
      </FormField>
      <Button type="submit" class="h-11" :disabled="busy">Save new password</Button>
    </form>
  </AuthLayout>
</template>
