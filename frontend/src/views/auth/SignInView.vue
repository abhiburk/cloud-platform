<script setup lang="ts">
import { Fingerprint } from 'lucide-vue-next'
import { ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'

import FormField from '@/components/forms/FormField.vue'
import PasswordInput from '@/components/forms/PasswordInput.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import AuthLayout from '@/layouts/AuthLayout.vue'
import { errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { passkeysSupported } from '@/lib/passkeys'
import { useAuth } from '@/stores/auth'
import { useSite } from '@/stores/site'
import CaptchaWidget from '@/components/auth/CaptchaWidget.vue'

const auth = useAuth()
const site = useSite()
const captcha = ref<InstanceType<typeof CaptchaWidget> | null>(null)
// The check shows once the server asks for it (after failed attempts), or from the start when it always asks.
const needsCaptcha = ref(!!site.captcha.provider && site.captcha.sign_in_after === 0)
const route = useRoute()
const router = useRouter()

const email = ref('')
const password = ref('')
const remember = ref(true)
const errors = ref<FieldErrors>({})
const failure = ref('')
const busy = ref(false)
const reset = route.query.reset === '1'

async function submit(): Promise<void> {
  busy.value = true
  errors.value = {}
  failure.value = ''
  let needsCode: boolean
  try {
    needsCode = await auth.signIn(email.value, password.value, remember.value, needsCaptcha.value ? await captcha.value?.getToken() : null)
  } catch (error) {
    captcha.value?.reset()
    errors.value = fieldErrors(error) ?? {}
    if (errors.value.captcha && site.captcha.provider) needsCaptcha.value = true
    if (!Object.keys(errors.value).length) failure.value = errorMessage(error)
    busy.value = false
    return
  }
  // Signed in. Moving on is the router's job; its failures are not sign-in failures.
  await router.push(needsCode ? { name: 'two-factor', query: route.query } : (route.query.redirect as string | undefined) ?? '/')
}

const passkeys = passkeysSupported()
async function withPasskey(): Promise<void> {
  busy.value = true
  failure.value = ''
  try {
    await auth.signInWithPasskey()
  } catch (error) {
    failure.value = error instanceof DOMException ? 'No passkey was used: the request was cancelled or timed out.' : errorMessage(error)
    busy.value = false
    return
  }
  await router.push((route.query.redirect as string | undefined) ?? '/')
}
</script>

<template>
  <AuthLayout>
    <form class="flex flex-col gap-5" novalidate @submit.prevent="submit">
      <div>
        <h1 class="text-2xl font-bold">Welcome back</h1>
        <p class="mt-1.5 text-sm text-muted-foreground">
          New here? <RouterLink :to="{ name: 'sign-up' }" class="font-semibold text-primary hover:underline">Create an account</RouterLink>
        </p>
      </div>
      <Alert v-if="reset"><AlertDescription>Your password was changed. Sign in with the new one.</AlertDescription></Alert>
      <Alert v-if="failure" variant="destructive"><AlertDescription>{{ failure }}</AlertDescription></Alert>
      <FormField id="email" label="Work email" :error="errors.email">
        <Input id="email" v-model="email" type="email" autocomplete="username" required :aria-invalid="!!errors.email" class="h-11" />
      </FormField>
      <FormField id="password" label="Password" :error="errors.password">
        <template #aside>
          <RouterLink :to="{ name: 'forgot-password' }" class="ml-auto text-sm text-primary hover:underline">Forgot password?</RouterLink>
        </template>
        <PasswordInput id="password" v-model="password" autocomplete="current-password" :invalid="!!errors.password" class="h-11" />
      </FormField>
      <div class="flex items-center gap-2">
        <Checkbox id="remember" v-model="remember" />
        <Label for="remember" class="text-sm font-normal">Keep me signed in</Label>
      </div>
      <div v-if="needsCaptcha" class="flex flex-col gap-1.5">
        <p class="text-sm text-muted-foreground">Please confirm you're not a robot to keep signing in.</p>
        <CaptchaWidget ref="captcha" action="sign_in" />
        <p v-if="errors.captcha" class="text-sm text-destructive">{{ errors.captcha }}</p>
      </div>
      <Button type="submit" class="h-11 text-[15px]" :disabled="busy">{{ busy ? 'Signing in…' : 'Sign in' }}</Button>
      <Button v-if="passkeys" type="button" variant="outline" class="h-11 text-[15px]" :disabled="busy" @click="withPasskey"><Fingerprint class="size-4" aria-hidden="true" />Sign in with a passkey</Button>
    </form>
  </AuthLayout>
</template>
