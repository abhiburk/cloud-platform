<script setup lang="ts">
import { ref, watch } from 'vue'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import { Button } from '@/components/ui/button'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { browserTimeZone, dateTimeText, timeZones } from '@/lib/dates'
import { useAuth } from '@/stores/auth'

/** The time zone portal dates are shown in (empty: this browser's). Invoices keep the dates printed on them. */
const auth = useAuth()
const timezone = ref('')
watch(() => auth.user, (u) => { timezone.value = u?.timezone ?? '' }, { immediate: true })
const zones = timeZones()
const error = ref('')
const saving = ref(false)
async function save(): Promise<void> {
  saving.value = true
  error.value = ''
  try {
    await api.patch('/api/v1/me', { timezone: timezone.value || null })
    await auth.fetchUser()
    toast.success('Saved')
  } catch (e) {
    error.value = fieldErrors(e)?.timezone ?? errorMessage(e)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <form class="flex flex-col gap-5 rounded-[22px] border bg-card p-6" @submit.prevent="save">
    <SectionHeader title="Time zone" hint="Dates in the portal use it. Invoices keep the dates printed on them (your billing account's time zone)." />
    <FormField id="timezone" label="Time zone" :error="error" :hint="`Now: ${dateTimeText(new Date().toISOString())}`">
      <select id="timezone" v-model="timezone" class="h-10 w-full rounded-md border bg-transparent px-3 text-sm dark:bg-input/30">
        <option value="">Automatic — this browser's ({{ browserTimeZone() }})</option>
        <option v-for="z in zones" :key="z" :value="z">{{ z.replace(/_/g, ' ') }}</option>
      </select>
    </FormField>
    <Button type="submit" class="h-10 self-start" :disabled="saving || timezone === (auth.user?.timezone ?? '')">{{ saving ? 'Saving…' : 'Save' }}</Button>
  </form>
</template>
