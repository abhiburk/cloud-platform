<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { AxiosError } from 'axios'
import { MailCheck } from 'lucide-vue-next'
import { computed, onMounted, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { toast } from 'vue-sonner'

import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import AuthLayout from '@/layouts/AuthLayout.vue'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { forgetPendingInvitation, rememberPendingInvitation } from '@/lib/invitations'
import { roles } from '@/lib/roles'
import { useAuth, type Role } from '@/stores/auth'

interface Preview { organization: string; role: Role; email: string; invited_by: string | null; status: 'pending' | 'accepted' | 'revoked' | 'expired' }

const route = useRoute()
const router = useRouter()
const auth = useAuth()
const queries = useQueryClient()
const token = String(route.params.token)

const preview = ref<Preview | null>(null)
const missing = ref(false)
const failure = ref('')
const busy = ref(false)

const usable = computed(() => preview.value?.status === 'pending')
const rightAccount = computed(() => auth.user?.email === preview.value?.email)
const back = { redirect: route.fullPath }

onMounted(async () => {
  try {
    preview.value = (await api.get<{ data: Preview }>(`/api/v1/invitations/${token}`)).data.data
    if (usable.value && !auth.user) rememberPendingInvitation(token)
    if (!usable.value) forgetPendingInvitation()
  } catch (e) {
    missing.value = e instanceof AxiosError && e.response?.status === 404
    if (!missing.value) failure.value = errorMessage(e)
    forgetPendingInvitation()
  }
})

async function accept(): Promise<void> {
  busy.value = true
  failure.value = ''
  try {
    await api.post(`/api/v1/invitations/${token}/accept`)
    forgetPendingInvitation()
    await auth.fetchUser()
    await queries.invalidateQueries({ queryKey: ['organizations'] })
    toast.success(`Welcome to ${preview.value?.organization}`)
    await router.push('/')
  } catch (e) {
    failure.value = fieldErrors(e)?.invitation ?? errorMessage(e)
  } finally {
    busy.value = false
  }
}

async function switchAccount(): Promise<void> {
  rememberPendingInvitation(token)
  await auth.signOut()
  await router.push({ name: 'sign-in', query: back })
}
</script>

<template>
  <AuthLayout>
    <div class="flex flex-col gap-5">
      <span class="flex size-12 items-center justify-center rounded-2xl bg-secondary text-primary"><MailCheck class="size-6" aria-hidden="true" /></span>

      <div v-if="!preview && !missing && !failure" class="flex flex-col gap-3" aria-busy="true">
        <Skeleton class="h-7 w-3/4" /><Skeleton class="h-4 w-full" /><Skeleton class="h-11 w-full" />
      </div>

      <template v-else-if="missing">
        <h1 class="text-2xl font-bold">This invitation link doesn't work</h1>
        <p class="text-sm text-muted-foreground">It may have been replaced by a newer email, or mistyped. Ask the person who invited you to send it again.</p>
      </template>

      <template v-else-if="preview">
        <div>
          <h1 class="text-2xl font-bold">Join {{ preview.organization }}</h1>
          <p class="mt-1.5 text-sm text-muted-foreground">
            {{ preview.invited_by ?? 'A teammate' }} invited <strong class="text-foreground">{{ preview.email }}</strong> as
            <strong class="text-foreground">{{ roles[preview.role].label }}</strong>: {{ roles[preview.role].can.toLowerCase() }}.
          </p>
        </div>

        <Alert v-if="!usable" variant="destructive">
          <AlertDescription>
            {{ preview.status === 'accepted' ? 'This invitation has already been used.' : preview.status === 'expired' ? 'This invitation has expired. Ask for a new one.' : 'This invitation was withdrawn.' }}
          </AlertDescription>
        </Alert>
        <Alert v-if="failure" variant="destructive"><AlertDescription>{{ failure }}</AlertDescription></Alert>

        <template v-if="usable">
          <template v-if="!auth.user">
            <Button as-child class="h-11"><RouterLink :to="{ name: 'sign-up', query: { ...back, email: preview.email } }">Create an account to join</RouterLink></Button>
            <Button as-child variant="outline" class="h-11"><RouterLink :to="{ name: 'sign-in', query: back }">I already have an account</RouterLink></Button>
          </template>
          <template v-else-if="!rightAccount">
            <p class="text-sm text-muted-foreground">You're signed in as {{ auth.user.email }}. This invitation is for {{ preview.email }}.</p>
            <Button class="h-11" @click="switchAccount">Sign in as {{ preview.email }}</Button>
          </template>
          <template v-else-if="!auth.user.email_verified">
            <p class="text-sm text-muted-foreground">Verify your email first; we sent you a link. Then come back to this page.</p>
            <Button as-child variant="outline" class="h-11"><RouterLink :to="{ name: 'verify-email' }">Go to email verification</RouterLink></Button>
          </template>
          <Button v-else class="h-11" :disabled="busy" @click="accept">{{ busy ? 'Joining…' : `Join ${preview.organization}` }}</Button>
        </template>
      </template>
    </div>
  </AuthLayout>
</template>
