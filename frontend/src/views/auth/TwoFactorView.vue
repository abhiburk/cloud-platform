<script setup lang="ts">
import { ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'

import FormField from '@/components/forms/FormField.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { InputOTP, InputOTPGroup, InputOTPSlot } from '@/components/ui/input-otp'
import AuthLayout from '@/layouts/AuthLayout.vue'
import { errorMessage, fieldErrors } from '@/lib/api'
import { useAuth } from '@/stores/auth'

const auth = useAuth()
const route = useRoute()
const router = useRouter()

const useRecovery = ref(false)
const code = ref('')
const recovery = ref('')
const error = ref('')
const busy = ref(false)

async function submit(): Promise<void> {
  busy.value = true
  error.value = ''
  try {
    await auth.confirmTwoFactor(useRecovery.value ? { recovery_code: recovery.value.trim() } : { code: code.value })
    await router.push((route.query.redirect as string | undefined) ?? '/')
  } catch (e) {
    const fields = fieldErrors(e)
    error.value = fields ? (fields.code ?? fields.recovery_code ?? 'That code is not valid.') : errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <AuthLayout>
    <form class="flex flex-col gap-5" @submit.prevent="submit">
      <div>
        <h1 class="text-2xl font-bold">Two-step sign-in</h1>
        <p class="mt-1.5 text-sm text-muted-foreground">
          {{ useRecovery ? 'Enter one of the recovery codes you saved.' : 'Enter the 6-digit code from your authenticator app.' }}
        </p>
      </div>
      <Alert v-if="error" variant="destructive"><AlertDescription>{{ error }}</AlertDescription></Alert>
      <div v-if="!useRecovery" class="flex justify-center">
        <InputOTP v-model="code" :maxlength="6" autocomplete="one-time-code" inputmode="numeric" aria-label="Authenticator code" @complete="submit">
          <InputOTPGroup>
            <InputOTPSlot v-for="i in 6" :key="i" :index="i - 1" class="size-12 font-mono text-xl" />
          </InputOTPGroup>
        </InputOTP>
      </div>
      <FormField v-else id="recovery" label="Recovery code">
        <Input id="recovery" v-model="recovery" autocomplete="one-time-code" class="h-11 font-mono" />
      </FormField>
      <Button type="submit" class="h-11" :disabled="busy || (!useRecovery && code.length < 6)">{{ busy ? 'Checking…' : 'Continue' }}</Button>
      <button type="button" class="text-sm font-semibold text-primary hover:underline" @click="useRecovery = !useRecovery">
        {{ useRecovery ? 'Use the authenticator app instead' : 'Lost your device? Use a recovery code' }}
      </button>
    </form>
  </AuthLayout>
</template>
