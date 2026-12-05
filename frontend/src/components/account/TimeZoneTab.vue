<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import { Button } from '@/components/ui/button'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { browserTimeZone, dateTimeText, timeZones } from '@/lib/dates'
import { useAuth } from '@/stores/auth'
import { useSite } from '@/stores/site'

/**
 * The time zone portal dates are shown in (empty: this browser's), and the language of your emails when the operator
 * offers more than English. Invoices keep the dates printed on them.
 */
const auth = useAuth()
const site = useSite()
const timezone = ref('')
const locale = ref('en')
watch(() => auth.user, (u) => { timezone.value = u?.timezone ?? ''; locale.value = u?.locale ?? 'en' }, { immediate: true })
const changed = computed(() => timezone.value !== (auth.user?.timezone ?? '') || locale.value !== (auth.user?.locale ?? 'en'))
const zones = timeZones()
const error = ref('')
const saving = ref(false)
async function save(): Promise<void> {
  saving.value = true
  error.value = ''
  try {
    await api.patch('/api/v1/me', { timezone: timezone.value || null, ...(site.languages.length > 1 ? { locale: locale.value } : {}) })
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
    <SectionHeader :title="site.languages.length > 1 ? 'Time zone and language' : 'Time zone'" hint="Dates in the portal use it. Invoices keep the dates printed on them (your billing account's time zone)." />
    <FormField id="timezone" label="Time zone" :error="error" :hint="`Now: ${dateTimeText(new Date().toISOString())}`">
      <select id="timezone" v-model="timezone" class="h-10 w-full rounded-md border bg-transparent px-3 text-sm dark:bg-input/30">
        <option value="">Automatic — this browser's ({{ browserTimeZone() }})</option>
        <option v-for="z in zones" :key="z" :value="z">{{ z.replace(/_/g, ' ') }}</option>
      </select>
    </FormField>
    <FormField v-if="site.languages.length > 1" id="locale" label="Email language" hint="Emails we send you use it when they have been translated; otherwise they come in English.">
      <select id="locale" v-model="locale" class="h-10 w-full rounded-md border bg-transparent px-3 text-sm dark:bg-input/30">
        <option v-for="l in site.languages" :key="l.code" :value="l.code">{{ l.name }}</option>
      </select>
    </FormField>
    <Button type="submit" class="self-start" :disabled="saving || !changed">{{ saving ? 'Saving…' : 'Save' }}</Button>
  </form>
</template>
