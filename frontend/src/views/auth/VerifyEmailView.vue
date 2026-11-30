<script setup lang="ts">
import { useEventListener } from '@vueuse/core'
import { Mail } from 'lucide-vue-next'
import { ref } from 'vue'
import { useRouter } from 'vue-router'

import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import AuthLayout from '@/layouts/AuthLayout.vue'
import { errorMessage } from '@/lib/api'
import { useAuth } from '@/stores/auth'

const auth = useAuth()
const router = useRouter()
const sent = ref(false)
const failure = ref('')
const busy = ref(false)

// The link in the email verifies in this browser and comes back here; coming back to the tab re-checks.
async function check(): Promise<void> {
  const user = await auth.fetchUser()
  if (user?.email_verified) await router.push('/')
}
useEventListener(window, 'focus', check)

async function resend(): Promise<void> {
  busy.value = true
  failure.value = ''
  try {
    await auth.resendVerification()
    sent.value = true
  } catch (error) {
    failure.value = errorMessage(error)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <AuthLayout>
    <div class="flex flex-col gap-5">
      <span class="flex size-13 items-center justify-center rounded-2xl bg-secondary text-primary"><Mail class="size-6" aria-hidden="true" /></span>
      <div>
        <h1 class="text-2xl font-bold">Check your email</h1>
        <p class="mt-1.5 text-sm text-muted-foreground">
          We sent a link to <strong class="text-foreground">{{ auth.user?.email }}</strong>. Open it in this browser to verify your email and continue.
        </p>
      </div>
      <Alert v-if="sent"><AlertDescription>A new link is on its way.</AlertDescription></Alert>
      <Alert v-if="failure" variant="destructive"><AlertDescription>{{ failure }}</AlertDescription></Alert>
      <Button class="h-11" @click="check">I've verified my email</Button>
      <div class="flex flex-wrap gap-2 text-sm text-muted-foreground">
        <span>Didn't get it?</span>
        <button type="button" class="font-semibold text-primary hover:underline disabled:opacity-50" :disabled="busy" @click="resend">Send another link</button>
        <span>·</span>
        <button type="button" class="font-semibold text-primary hover:underline" @click="auth.signOut().then(() => router.push({ name: 'sign-up' }))">Use another email</button>
      </div>
    </div>
  </AuthLayout>
</template>
