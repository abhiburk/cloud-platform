<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { ref } from 'vue'
import { useRouter } from 'vue-router'

import FormField from '@/components/forms/FormField.vue'
import PasswordInput from '@/components/forms/PasswordInput.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { useAuth } from '@/stores/auth'

/** Deleting your own account: not while you own an organization; otherwise with your password, for good. */
const auth = useAuth()
const router = useRouter()
const { data } = useQuery({ queryKey: ['account-deletion'], queryFn: async () => (await api.get<{ data: { owned_organizations: string[] } }>('/api/v1/me/deletion')).data.data })
const password = ref('')
const error = ref('')
const busy = ref(false)
async function remove(): Promise<void> {
  busy.value = true
  error.value = ''
  try {
    await api.delete('/api/v1/me', { data: { password: password.value } })
    auth.user = null
    await router.replace({ name: 'sign-in' })
  } catch (e) {
    const f = fieldErrors(e)
    error.value = f?.password ?? f?.account ?? errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section class="flex flex-col gap-5 rounded-[22px] border border-destructive/30 bg-card p-6">
    <SectionHeader title="Delete account" hint="Your account, sign-ins, API tokens, passkeys and notifications are deleted for good. Organizations you belong to keep their resources and invoices." />
    <Alert v-if="data?.owned_organizations.length" variant="destructive">
      <AlertDescription>You own {{ data.owned_organizations.join(', ') }}. Transfer ownership to someone else (Team) or close {{ data.owned_organizations.length === 1 ? 'it' : 'them' }} (Organization → Settings) first.</AlertDescription>
    </Alert>
    <form v-else class="flex flex-col gap-3" @submit.prevent="remove">
      <p class="text-sm">You leave every organization you're in. Activity that names you will say "Deleted user". We email {{ auth.user?.email }} once it's done.</p>
      <FormField id="delete-password" label="Your password" :error="error"><PasswordInput id="delete-password" v-model="password" autocomplete="current-password" /></FormField>
      <Button type="submit" class="h-10 self-start bg-destructive text-white hover:bg-destructive/90" :disabled="busy || !password">{{ busy ? 'Deleting…' : 'Delete my account' }}</Button>
    </form>
  </section>
</template>
