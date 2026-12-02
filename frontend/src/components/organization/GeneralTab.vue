<script setup lang="ts">
import { ref, watch } from 'vue'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { useAuth } from '@/stores/auth'

/** The organization's name (owners and admins). Invoices keep the legal name from the billing profile. */
const auth = useAuth()
const name = ref(auth.organization?.name ?? '')
watch(() => auth.organization?.name, (n) => { name.value = n ?? '' })
const error = ref('')
const busy = ref(false)
async function save(): Promise<void> {
  busy.value = true
  error.value = ''
  try {
    await api.patch(`/api/v1/organizations/${auth.organization!.id}`, { name: name.value.trim() })
    await auth.fetchUser()
    toast.success('Saved')
  } catch (e) {
    error.value = fieldErrors(e)?.name ?? errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <form class="flex flex-col gap-5 rounded-[22px] border bg-card p-6" @submit.prevent="save">
    <SectionHeader title="General" hint="How the organization is named in the portal. Invoices use the legal name in the billing profile." />
    <FormField id="org-name" label="Organization name" :error="error">
      <Input id="org-name" v-model="name" class="h-10" maxlength="120" :disabled="!auth.can('organization.update')" />
    </FormField>
    <dl class="grid gap-3 text-sm sm:grid-cols-2">
      <div><dt class="text-[12px] text-muted-foreground">Account number</dt><dd class="font-mono font-medium">{{ auth.organization?.account_number ?? '—' }}</dd></div>
      <div><dt class="text-[12px] text-muted-foreground">Organization ID</dt><dd class="font-mono font-medium break-all">{{ auth.organization?.id }}</dd></div>
    </dl>
    <div v-if="auth.can('organization.update')" class="flex justify-end border-t pt-5">
      <Button type="submit" class="h-10 px-6" :disabled="busy || !name.trim() || name.trim() === auth.organization?.name">{{ busy ? 'Saving…' : 'Save' }}</Button>
    </div>
  </form>
</template>
