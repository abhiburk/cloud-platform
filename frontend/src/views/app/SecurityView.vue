<script setup lang="ts">
import { AxiosError } from 'axios'
import { ShieldCheck } from 'lucide-vue-next'
import { ref } from 'vue'
import { RouterLink } from 'vue-router'

import PasskeysCard from '@/components/account/PasskeysCard.vue'
import SessionsCard from '@/components/account/SessionsCard.vue'
import FormField from '@/components/forms/FormField.vue'
import PasswordInput from '@/components/forms/PasswordInput.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { InputOTP, InputOTPGroup, InputOTPSlot } from '@/components/ui/input-otp'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { useAuth } from '@/stores/auth'

const auth = useAuth()

type Step = 'idle' | 'password' | 'scan' | 'codes'
const step = ref<Step>('idle')
const password = ref('')
const qrSvg = ref('')
const secret = ref('')
const code = ref('')
const recoveryCodes = ref<string[]>([])
const error = ref('')
const busy = ref(false)
let pending: (() => Promise<void>) | null = null

/** Fortify asks to confirm the password (HTTP 423) before two-step changes; ask, then repeat the action. */
async function guarded(action: () => Promise<void>): Promise<void> {
  error.value = ''
  busy.value = true
  try {
    await action()
  } catch (e) {
    if (e instanceof AxiosError && e.response?.status === 423) {
      pending = action
      step.value = 'password'
    } else {
      error.value = fieldErrors(e)?.code ?? errorMessage(e)
    }
  } finally {
    busy.value = false
  }
}

async function confirmPassword(): Promise<void> {
  await guarded(async () => {
    await api.post('/auth/user/confirm-password', { password: password.value })
    password.value = ''
    const next = pending
    pending = null
    if (next) await next()
  })
}

const enable = () =>
  guarded(async () => {
    await api.post('/auth/user/two-factor-authentication')
    qrSvg.value = (await api.get<{ svg: string }>('/auth/user/two-factor-qr-code')).data.svg
    secret.value = (await api.get<{ secretKey: string }>('/auth/user/two-factor-secret-key')).data.secretKey
    step.value = 'scan'
  })

const confirmCode = () =>
  guarded(async () => {
    await api.post('/auth/user/confirmed-two-factor-authentication', { code: code.value })
    recoveryCodes.value = (await api.get<string[]>('/auth/user/two-factor-recovery-codes')).data
    await auth.fetchUser()
    step.value = 'codes'
  })

const disable = () =>
  guarded(async () => {
    await api.delete('/auth/user/two-factor-authentication')
    await auth.fetchUser()
    step.value = 'idle'
  })
</script>

<template>
  <div class="flex max-w-3xl flex-col gap-6">
    <div>
      <h1 class="text-[26px] font-bold tracking-tight">Sign-in and security</h1>
      <p class="mt-1 text-muted-foreground">How you sign in, and where you're signed in. Your password is on the <RouterLink :to="{ name: 'account' }" class="font-semibold text-primary hover:underline">Account</RouterLink> page.</p>
    </div>
    <section class="flex flex-col gap-5 rounded-[22px] border bg-card p-6">
      <SectionHeader title="Two-step sign-in" hint="A code from an authenticator app every time you sign in.">
        <span
          class="rounded-full px-3 py-1.5 text-[13px] font-semibold whitespace-nowrap"
          :class="auth.user?.two_factor_enabled ? 'bg-success text-success-foreground' : 'bg-warning text-warning-foreground'"
        >{{ auth.user?.two_factor_enabled ? '✓ On' : 'Off' }}</span>
      </SectionHeader>
      <Alert v-if="error" variant="destructive"><AlertDescription>{{ error }}</AlertDescription></Alert>

      <form v-if="step === 'password'" class="flex flex-col gap-3" @submit.prevent="confirmPassword">
        <FormField id="confirm-password" label="Confirm your password" hint="Needed before changing two-step sign-in.">
          <PasswordInput id="confirm-password" v-model="password" autocomplete="current-password" class="h-11" />
        </FormField>
        <Button type="submit" class="h-11 self-start" :disabled="busy">Confirm</Button>
      </form>

      <div v-else-if="step === 'scan'" class="flex flex-wrap gap-6">
        <div class="rounded-2xl border bg-white p-3" aria-label="QR code to scan with your authenticator app" role="img" v-html="qrSvg" />
        <form class="flex min-w-64 flex-1 flex-col gap-3" @submit.prevent="confirmCode">
          <p class="text-sm text-muted-foreground">Scan the code with Google Authenticator, 1Password or similar, or type this key:</p>
          <code class="rounded-lg bg-muted px-3 py-2 font-mono text-sm break-all">{{ secret }}</code>
          <p class="text-sm font-semibold">Then enter the 6-digit code it shows</p>
          <InputOTP v-model="code" :maxlength="6" inputmode="numeric" aria-label="Authenticator code" @complete="confirmCode">
            <InputOTPGroup><InputOTPSlot v-for="i in 6" :key="i" :index="i - 1" class="size-11 font-mono text-lg" /></InputOTPGroup>
          </InputOTP>
          <Button type="submit" class="h-11 self-start" :disabled="busy || code.length < 6">Turn on</Button>
        </form>
      </div>

      <div v-else-if="step === 'codes'" class="flex flex-col gap-3">
        <Alert><AlertDescription>Two-step sign-in is on. Save these recovery codes somewhere safe; each works once if you lose your device.</AlertDescription></Alert>
        <ul class="grid grid-cols-2 gap-2 rounded-2xl bg-muted p-4 font-mono text-sm">
          <li v-for="c in recoveryCodes" :key="c">{{ c }}</li>
        </ul>
        <Button variant="outline" class="h-10 self-start" @click="step = 'idle'">I've saved them</Button>
      </div>

      <div v-else class="flex flex-wrap items-center gap-3">
        <ShieldCheck class="size-5 text-primary" aria-hidden="true" />
        <p class="flex-1 text-sm text-muted-foreground">
          {{ auth.user?.two_factor_enabled ? 'Your account asks for a code at every sign-in.' : 'Protect your account and organization from stolen passwords.' }}
        </p>
        <Button v-if="!auth.user?.two_factor_enabled" class="h-10" :disabled="busy" @click="enable">Turn on</Button>
        <Button v-else variant="outline" class="h-10" :disabled="busy" @click="disable">Turn off</Button>
      </div>
    </section>
    <PasskeysCard />
    <SessionsCard />
  </div>
</template>
