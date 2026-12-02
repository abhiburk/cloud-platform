<script setup lang="ts">
import { computed, ref, watch } from 'vue'

import FormField from '@/components/forms/FormField.vue'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Textarea } from '@/components/ui/textarea'
import { errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { quotaAmount, quotasApi, type QuotaResource } from '@/lib/quotas'

/** Ask us for a higher limit on one resource, in total or for one of its regions; we decide in the admin. */
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{ org: string; resource: QuotaResource | null }>()
const emit = defineEmits<{ requested: [] }>()

const region = ref('')
const amount = ref('')
const reason = ref('')
const errors = ref<FieldErrors>({})
const failure = ref('')
const busy = ref(false)
const current = computed(() => (region.value ? props.resource?.regions.find((r) => r.region_id === region.value)?.limit : props.resource?.limit) ?? null)
watch(open, (o) => { if (o) { region.value = ''; amount.value = ''; reason.value = ''; errors.value = {}; failure.value = '' } })

async function send(): Promise<void> {
  if (!props.resource) return
  busy.value = true
  errors.value = {}
  failure.value = ''
  try {
    await quotasApi.request(props.org, { resource: props.resource.key, region_id: region.value || null, requested_limit: Number(amount.value), reason: reason.value.trim() })
    emit('requested')
    open.value = false
  } catch (e) {
    errors.value = fieldErrors(e) ?? {}
    if (!Object.keys(errors.value).length) failure.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent class="sm:max-w-md">
      <DialogHeader>
        <DialogTitle>Ask for a higher limit: {{ resource?.label }}</DialogTitle>
        <DialogDescription>We usually answer within a working day; you will get a notification either way.</DialogDescription>
      </DialogHeader>
      <form v-if="resource" class="flex min-w-0 flex-col gap-4" @submit.prevent="send">
        <p v-if="failure" class="text-sm font-medium text-destructive">{{ failure }}</p>
        <FormField v-if="resource.regions.length" id="limit-region" label="Where" :error="errors.region_id">
          <select id="limit-region" v-model="region" class="h-10 w-full rounded-md border bg-transparent px-3 text-sm dark:bg-input/30">
            <option value="">All regions together</option>
            <option v-for="r in resource.regions" :key="r.region_id" :value="r.region_id">{{ r.region }}</option>
          </select>
        </FormField>
        <FormField id="limit-amount" :label="`New limit${resource.unit === 'gb' ? ' (GB)' : ''}`" :error="errors.requested_limit ?? errors.resource"
          :hint="current === null ? 'There is no limit today.' : `Today: ${quotaAmount(current, resource.unit)}.`">
          <Input id="limit-amount" v-model="amount" type="number" inputmode="numeric" :min="(current ?? 0) + 1" class="h-10" :aria-invalid="!!(errors.requested_limit ?? errors.resource)" />
        </FormField>
        <FormField id="limit-reason" label="What it is for" :error="errors.reason" hint="A sentence or two helps us decide quickly.">
          <Textarea id="limit-reason" v-model="reason" rows="3" maxlength="1000" :aria-invalid="!!errors.reason" />
        </FormField>
        <DialogFooter>
          <Button type="button" variant="outline" @click="open = false">Cancel</Button>
          <Button type="submit" :disabled="busy || !amount || reason.trim().length < 10">{{ busy ? 'Sending…' : 'Send request' }}</Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
</template>
