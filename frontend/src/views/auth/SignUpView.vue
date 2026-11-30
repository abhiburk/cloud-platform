<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { RouterLink, useRouter } from 'vue-router'

import FormField from '@/components/forms/FormField.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import AuthLayout from '@/layouts/AuthLayout.vue'
import { errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { countries } from '@/lib/countries'
import { useAuth } from '@/stores/auth'

const auth = useAuth()
const router = useRouter()

const form = reactive({ name: '', email: '', password: '', country_code: 'IN', mobile: '', terms: false })
const errors = ref<FieldErrors>({})
const failure = ref('')
const busy = ref(false)
const india = computed(() => form.country_code === 'IN')

// Strength only guides; the server enforces 12+ characters and rejects passwords found in known breaches.
const strength = computed(() => {
  const p = form.password
  return [p.length >= 12, p.length >= 16, /[^A-Za-z0-9]/.test(p) || /\d/.test(p), /[A-Z]/.test(p) && /[a-z]/.test(p)].filter(Boolean).length
})

async function submit(): Promise<void> {
  busy.value = true
  errors.value = {}
  failure.value = ''
  try {
    const mobile = form.mobile.replace(/[\s-]/g, '')
    await auth.signUp({ ...form, mobile: mobile === '' ? null : mobile, password_confirmation: form.password })
    await router.push({ name: 'verify-email' })
  } catch (error) {
    errors.value = fieldErrors(error) ?? {}
    if (!Object.keys(errors.value).length) failure.value = errorMessage(error)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <AuthLayout>
    <form class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <div>
        <h1 class="text-2xl font-bold">Create your account</h1>
        <p class="mt-1.5 text-sm text-muted-foreground">Free to sign up. You only pay for what you run.</p>
      </div>
      <Alert v-if="failure" variant="destructive"><AlertDescription>{{ failure }}</AlertDescription></Alert>
      <FormField id="name" label="Full name" :error="errors.name">
        <Input id="name" v-model="form.name" autocomplete="name" :aria-invalid="!!errors.name" class="h-11" />
      </FormField>
      <FormField id="email" label="Work email" :error="errors.email" hint="You'll sign in with this, and invoices go here unless you change it.">
        <Input id="email" v-model="form.email" type="email" autocomplete="email" :aria-invalid="!!errors.email" class="h-11" />
      </FormField>
      <FormField id="password" label="Password" :error="errors.password" hint="At least 12 characters. Passwords found in known leaks are refused.">
        <Input id="password" v-model="form.password" type="password" autocomplete="new-password" :aria-invalid="!!errors.password" class="h-11" />
        <div class="flex gap-1" aria-hidden="true">
          <span v-for="i in 4" :key="i" class="h-1 flex-1 rounded-full" :class="i <= strength ? 'bg-primary' : 'bg-border'" />
        </div>
      </FormField>
      <div class="grid grid-cols-[150px_minmax(0,1fr)] gap-3">
        <FormField id="country" label="Country" :error="errors.country_code">
          <select id="country" v-model="form.country_code" class="h-11 rounded-lg border border-input bg-card px-2.5 text-sm" autocomplete="country">
            <option v-for="c in countries" :key="c.code" :value="c.code">{{ c.name }}</option>
          </select>
        </FormField>
        <FormField id="mobile" label="Mobile" :optional="!india" :error="errors.mobile" :hint="india ? 'Needed for Aadhaar OTP. Include +91.' : undefined">
          <Input id="mobile" v-model="form.mobile" type="tel" autocomplete="tel" placeholder="+91 98200 12345" :aria-invalid="!!errors.mobile" class="h-11 font-mono" />
        </FormField>
      </div>
      <div class="flex flex-col gap-1">
        <div class="flex items-start gap-2.5">
          <Checkbox id="terms" v-model="form.terms" class="mt-0.5" :aria-invalid="!!errors.terms" />
          <Label for="terms" class="text-sm leading-relaxed font-normal text-muted-foreground">
            I agree to the <a href="#" class="text-primary hover:underline">Terms of service</a> and <a href="#" class="text-primary hover:underline">Privacy policy</a>.
          </Label>
        </div>
        <p v-if="errors.terms" class="text-sm font-medium text-destructive">Please accept the terms to continue.</p>
      </div>
      <Button type="submit" class="h-11 text-[15px]" :disabled="busy">{{ busy ? 'Creating your account…' : 'Create account' }}</Button>
      <p class="text-center text-sm text-muted-foreground">
        Already have an account? <RouterLink :to="{ name: 'sign-in' }" class="font-semibold text-primary hover:underline">Sign in</RouterLink>
      </p>
    </form>
  </AuthLayout>
</template>
