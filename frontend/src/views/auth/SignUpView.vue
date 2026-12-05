<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'

import CountryCombobox from '@/components/forms/CountryCombobox.vue'
import FormField from '@/components/forms/FormField.vue'
import PasswordInput from '@/components/forms/PasswordInput.vue'
import PasswordStrength from '@/components/forms/PasswordStrength.vue'
import PhoneInput from '@/components/forms/PhoneInput.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import AuthLayout from '@/layouts/AuthLayout.vue'
import { errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { useAuth } from '@/stores/auth'
import { useSite } from '@/stores/site'
import CaptchaWidget from '@/components/auth/CaptchaWidget.vue'

const auth = useAuth()
const site = useSite()
/** The documents accepted by ticking the box; no box until the operator publishes them. */
const signUpDocs = computed(() => site.legal.filter((d) => d.accepted_at_sign_up))
const router = useRouter()
const route = useRoute()

const form = reactive({ name: '', email: typeof route.query.email === 'string' ? route.query.email : '', password: '', country_code: site.brand.default_country, mobile: null as string | null, terms: false })
const mobileValid = ref(true)
const errors = ref<FieldErrors>({})
const failure = ref('')
const busy = ref(false)
const captcha = ref<InstanceType<typeof CaptchaWidget> | null>(null)
const india = computed(() => form.country_code === 'IN')

async function submit(): Promise<void> {
  errors.value = {}
  failure.value = ''
  if (!mobileValid.value) {
    errors.value = { mobile: 'That is not a valid mobile number for the chosen country code.' }
    return
  }
  busy.value = true
  try {
    await auth.signUp({ ...form, password_confirmation: form.password, captcha_token: await captcha.value?.getToken() })
    await router.push({ name: 'verify-email' })
  } catch (error) {
    captcha.value?.reset()
    errors.value = fieldErrors(error) ?? {}
    if (!Object.keys(errors.value).length) failure.value = errorMessage(error)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <AuthLayout>
    <form class="flex flex-col gap-3" novalidate @submit.prevent="submit">
      <div>
        <h1 class="text-2xl font-bold">Create your account</h1>
        <p class="mt-1 text-sm text-muted-foreground">Free to sign up. You only pay for what you run.</p>
      </div>
      <Alert v-if="failure" variant="destructive"><AlertDescription>{{ failure }}</AlertDescription></Alert>
      <FormField id="name" label="Full name" :error="errors.name">
        <Input id="name" v-model="form.name" autocomplete="name" :aria-invalid="!!errors.name" class="h-10" />
      </FormField>
      <FormField id="email" label="Work email" :error="errors.email" hint="You'll sign in with this, and invoices go here unless you change it.">
        <Input id="email" v-model="form.email" type="email" autocomplete="email" :aria-invalid="!!errors.email" class="h-10" />
      </FormField>
      <FormField id="password" label="Password" :error="errors.password">
        <PasswordInput id="password" v-model="form.password" autocomplete="new-password" :invalid="!!errors.password" class="h-10" />
        <PasswordStrength id="password-rule" :password="form.password" />
      </FormField>
      <FormField id="country" label="Country" :error="errors.country_code">
        <CountryCombobox id="country" v-model="form.country_code" :invalid="!!errors.country_code" />
      </FormField>
      <FormField id="mobile" label="Mobile" :optional="!india" :error="errors.mobile" hint="Used for security checks and urgent alerts about your services.">
        <PhoneInput id="mobile" v-model="form.mobile" v-model:valid="mobileValid" :default-country="form.country_code" :invalid="!!errors.mobile" />
      </FormField>
      <div v-if="signUpDocs.length" class="flex flex-col gap-1">
        <div class="flex items-start gap-2.5">
          <Checkbox id="terms" v-model="form.terms" class="mt-0.5" :aria-invalid="!!errors.terms" />
          <Label for="terms" class="block text-sm leading-relaxed font-normal text-muted-foreground">
            <span
              >I agree to the
              <template v-for="(doc, i) in signUpDocs" :key="doc.kind"
                ><template v-if="i > 0"> and </template
                ><a :href="site.href(doc)" target="_blank" rel="noopener" class="text-primary hover:underline">{{ doc.title }}</a></template
              >.</span
            >
          </Label>
        </div>
        <p v-if="errors.terms" class="text-sm font-medium text-destructive">Please accept the terms to continue.</p>
      </div>
      <FormField v-if="site.captcha.provider && site.captcha.provider !== 'recaptcha_v3'" id="captcha" label="Robot check" :error="errors.captcha">
        <CaptchaWidget ref="captcha" action="sign_up" />
      </FormField>
      <CaptchaWidget v-else-if="site.captcha.provider" ref="captcha" action="sign_up" />
      <p v-if="errors.captcha && site.captcha.provider === 'recaptcha_v3'" class="text-sm text-destructive">{{ errors.captcha }}</p>
      <Button type="submit" class="mt-1 h-11 text-[15px]" :disabled="busy">{{ busy ? 'Creating your account…' : 'Create account' }}</Button>
      <p class="text-center text-sm text-muted-foreground">
        Already have an account? <RouterLink :to="{ name: 'sign-in' }" class="font-semibold text-primary hover:underline">Sign in</RouterLink>
      </p>
    </form>
  </AuthLayout>
</template>
