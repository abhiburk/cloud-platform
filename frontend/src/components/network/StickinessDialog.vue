<script setup lang="ts">
import { computed, ref, watch } from 'vue'

import FormField from '@/components/forms/FormField.vue'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { errorMessage, fieldErrors } from '@/lib/api'
import { publicIpApi, type LoadBalancer, type StickinessMethod } from '@/lib/compute'

/** CloudStack's "Configure sticky policy": keep a client on the same machine by a cookie or its address. */
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{ org: string; balancer: LoadBalancer | null }>()
const emit = defineEmits<{ saved: [LoadBalancer] }>()

type Choice = StickinessMethod | 'none'
const methods: { value: Choice; title: string; text: string }[] = [
  { value: 'none', title: 'None', text: 'Each request may go to any machine.' },
  { value: 'LbCookie', title: 'Load balancer cookie', text: 'The balancer sets a cookie naming the machine; the browser sends it back.' },
  { value: 'AppCookie', title: 'Application cookie', text: 'Follows a session cookie your application already sets, like JSESSIONID.' },
  { value: 'SourceBased', title: 'Client address', text: 'Requests from the same IP address go to the same machine. Works for any protocol.' },
]
const form = ref({ method: 'none' as Choice, cookieName: '', holdtime: '', expire: '', tableSize: '' })
const errors = ref<Record<string, string>>({})
const failure = ref('')
const busy = ref(false)
watch(open, (o) => {
  if (!o || !props.balancer) return
  const s = props.balancer.stickiness
  form.value = { method: s?.method ?? 'none', cookieName: s?.params['cookie-name'] ?? '', holdtime: s?.params.holdtime ?? '', expire: s?.params.expire ?? '', tableSize: s?.params.tablesize ?? '' }
  errors.value = {}
  failure.value = ''
})
const method = computed(() => form.value.method)

async function save() {
  if (!props.balancer) return
  busy.value = true
  errors.value = {}
  failure.value = ''
  const f = form.value
  try {
    emit('saved', await publicIpApi.stickiness(props.org, props.balancer.id, {
      method: f.method,
      ...(f.method === 'LbCookie' || f.method === 'AppCookie' ? { cookie_name: f.cookieName.trim() || undefined } : {}),
      ...(f.method === 'AppCookie' ? { holdtime: f.holdtime.trim() || undefined } : {}),
      ...(f.method === 'SourceBased' ? { expire: f.expire.trim() || undefined, table_size: f.tableSize.trim() || undefined } : {}),
    }))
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
    <DialogContent class="sm:max-w-lg">
      <DialogHeader>
        <DialogTitle>Sticky sessions for {{ balancer?.name }}</DialogTitle>
        <DialogDescription>Keep each client on the same machine, so sessions kept in a machine's memory survive.</DialogDescription>
      </DialogHeader>
      <form class="flex min-w-0 flex-col gap-4" @submit.prevent="save">
        <p v-if="failure || errors.method" class="rounded-xl bg-destructive/10 p-3 text-[13px] text-destructive" role="alert">{{ failure || errors.method }}</p>
        <fieldset class="grid gap-2 sm:grid-cols-2">
          <legend class="sr-only">Method</legend>
          <label v-for="m in methods" :key="m.value" class="flex cursor-pointer flex-col gap-1 rounded-2xl border p-3 text-sm transition-colors"
            :class="method === m.value ? 'border-primary bg-primary/5' : 'hover:border-primary/40'">
            <span class="flex items-center gap-2 font-semibold"><input v-model="form.method" type="radio" name="stickiness" :value="m.value" class="accent-primary" />{{ m.title }}</span>
            <span class="text-[12.5px] text-muted-foreground">{{ m.text }}</span>
          </label>
        </fieldset>
        <div v-if="method === 'LbCookie' || method === 'AppCookie'" class="grid gap-4 sm:grid-cols-2">
          <FormField id="sticky-cookie" label="Cookie name" :error="errors.cookie_name" :optional="method === 'LbCookie'">
            <Input id="sticky-cookie" v-model="form.cookieName" class="h-10 font-mono" :placeholder="method === 'AppCookie' ? 'JSESSIONID' : 'SERVERID'" spellcheck="false" />
          </FormField>
          <FormField v-if="method === 'AppCookie'" id="sticky-hold" label="Remember for" :error="errors.holdtime" optional>
            <Input id="sticky-hold" v-model="form.holdtime" class="h-10 font-mono" placeholder="3h" />
          </FormField>
        </div>
        <div v-if="method === 'SourceBased'" class="grid gap-4 sm:grid-cols-2">
          <FormField id="sticky-expire" label="Remember for" :error="errors.expire" optional>
            <Input id="sticky-expire" v-model="form.expire" class="h-10 font-mono" placeholder="30m" />
          </FormField>
          <FormField id="sticky-table" label="Clients remembered" :error="errors.table_size" optional>
            <Input id="sticky-table" v-model="form.tableSize" class="h-10 font-mono" placeholder="200k" />
          </FormField>
        </div>
        <p class="text-[12.5px] text-muted-foreground">Changing it replaces the current setting: for a few seconds requests are shared without stickiness.</p>
        <DialogFooter>
          <Button type="button" variant="outline" @click="open = false">Cancel</Button>
          <Button type="submit" :disabled="busy || (method === 'AppCookie' && !form.cookieName.trim())">{{ busy ? 'Saving…' : 'Save' }}</Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
</template>
