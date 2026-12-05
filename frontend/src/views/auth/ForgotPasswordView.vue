<script setup lang="ts">
import { ref } from 'vue'
import { RouterLink } from 'vue-router'

import FormField from '@/components/forms/FormField.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import AuthLayout from '@/layouts/AuthLayout.vue'
import { errorMessage, fieldErrors } from '@/lib/api'
import { useAuth } from '@/stores/auth'
import { useSite } from '@/stores/site'
import CaptchaWidget from '@/components/auth/CaptchaWidget.vue'

const auth = useAuth()
const site = useSite()
const captcha = ref<InstanceType<typeof CaptchaWidget> | null>(null)
const captchaError = ref('')
const email = ref('')
const done = ref(false)
const error = ref('')
const busy = ref(false)

async function submit(): Promise<void> {
  busy.value = true
  error.value = ''
  captchaError.value = ''
  try {
    await auth.requestPasswordReset(email.value, await captcha.value?.getToken())
    done.value = true
  } catch (e) {
    captcha.value?.reset()
    const fields = fieldErrors(e)
    captchaError.value = fields?.captcha ?? ''
    error.value = fields?.email ?? (captchaError.value ? '' : errorMessage(e))
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <AuthLayout>
    <form class="flex flex-col gap-5" novalidate @submit.prevent="submit">
      <div>
        <h1 class="text-2xl font-bold">Reset your password</h1>
        <p class="mt-1.5 text-sm text-muted-foreground">We'll email you a link to choose a new one.</p>
      </div>
      <Alert v-if="done"><AlertDescription>If an account uses that email, a reset link is on its way.</AlertDescription></Alert>
      <FormField id="email" label="Work email" :error="error">
        <Input id="email" v-model="email" type="email" autocomplete="email" class="h-11" />
      </FormField>
      <CaptchaWidget v-if="site.captcha.provider" ref="captcha" action="forgot_password" />
      <p v-if="captchaError" class="text-sm text-destructive">{{ captchaError }}</p>
      <Button type="submit" class="h-11" :disabled="busy">Send reset link</Button>
      <RouterLink :to="{ name: 'sign-in' }" class="text-center text-sm font-semibold text-primary hover:underline">Back to sign in</RouterLink>
    </form>
  </AuthLayout>
</template>
