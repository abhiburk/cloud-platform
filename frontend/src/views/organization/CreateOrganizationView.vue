<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { ref } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import AuthLayout from '@/layouts/AuthLayout.vue'
import { errorMessage, fieldErrors } from '@/lib/api'
import { useAuth } from '@/stores/auth'

const auth = useAuth()
const router = useRouter()
const queries = useQueryClient()
const first = !auth.organization
const name = ref('')
const error = ref('')
const failure = ref('')
const busy = ref(false)

async function submit(): Promise<void> {
  busy.value = true
  error.value = ''
  failure.value = ''
  try {
    const organization = await auth.createOrganization(name.value)
    await queries.invalidateQueries({ queryKey: ['organizations'] })
    toast.success(`${organization.name} is ready`)
    await router.push({ name: 'onboarding' })
  } catch (e) {
    const fields = fieldErrors(e)
    if (fields) error.value = fields.name ?? 'Check the name.'
    else failure.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <AuthLayout>
    <form class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <div>
        <h1 class="text-2xl font-bold">{{ first ? 'Name your organization' : 'Create another organization' }}</h1>
        <p class="mt-1 text-sm text-muted-foreground">
          Your machines, team and invoices live in an organization. Use your company's name, or your own for personal projects.
        </p>
      </div>
      <Alert v-if="failure" variant="destructive"><AlertDescription>{{ failure }}</AlertDescription></Alert>
      <FormField id="org-name" label="Organization name" :error="error" hint="You can rename it later. The billing profile comes next.">
        <Input id="org-name" v-model="name" autocomplete="organization" placeholder="Globex Technologies" :aria-invalid="!!error" class="h-10" />
      </FormField>
      <Button type="submit" class="mt-1 h-11" :disabled="busy || name.trim().length < 2">{{ busy ? 'Creating…' : 'Continue' }}</Button>
      <RouterLink v-if="!first" to="/" class="text-center text-sm font-semibold text-primary hover:underline">Cancel</RouterLink>
    </form>
  </AuthLayout>
</template>
