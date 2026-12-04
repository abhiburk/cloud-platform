<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'

import FormField from '@/components/forms/FormField.vue'
import ImageStoragePrice from '@/components/images/ImageStoragePrice.vue'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { errorMessage, fieldErrors } from '@/lib/api'
import { imagesApi, snapshotApi, storageApi } from '@/lib/compute'
import { startTask } from '@/lib/tasks'

/**
 * Create template (CloudStack's, on a snapshot or a volume): a template of the organization's own from a boot disk, made
 * by the cloud; it then shows in My templates and makes machines.
 */
const props = defineProps<{ org: string; from: 'snapshot' | 'volume'; source: { id: string; name: string; region_id: string; size_gb?: number } | null }>()
const open = defineModel<boolean>('open', { required: true })
const queries = useQueryClient()
const form = ref({ name: '', description: '', osType: '', os: 'auto', sshKey: true, password: false, username: '' })
const errors = ref<Record<string, string>>({})
const busy = ref(false)
const done = ref<string | null>(null)
watch(open, (o) => {
  if (o && props.source) { form.value = { name: `${props.source.name}-template`.slice(0, 60), description: '', osType: '', os: 'auto', sshKey: true, password: false, username: '' }; errors.value = {}; done.value = null }
})
const { data: osTypes } = useQuery({ queryKey: computed(() => ['os-types', props.org, props.source?.region_id]), queryFn: () => imagesApi.osTypes(props.org, props.source!.region_id),
  enabled: computed(() => open.value && !!props.source), staleTime: 60 * 60 * 1000 })
const osFilter = ref('')
const osShown = computed(() => (osTypes.value?.data ?? []).filter((t) => t.name.toLowerCase().includes(osFilter.value.toLowerCase())).slice(0, 200))
async function create(): Promise<void> {
  if (!props.source) return
  busy.value = true
  errors.value = {}
  const f = form.value
  const body = { name: f.name.trim(), description: f.description.trim() || null, os_type_id: f.osType, ssh_key_enabled: f.sshKey, password_enabled: f.password,
    default_username: f.username.trim() || null, operating_system_id: f.os === 'auto' ? null : f.os }
  try {
    const made = props.from === 'snapshot' ? await snapshotApi.toTemplate(props.org, props.source.id, body) : await storageApi.toTemplate(props.org, props.source.id, body)
    startTask(`Creating template ${made.name}`)
    await queries.invalidateQueries({ queryKey: ['private-images', props.org] })
    done.value = made.name
  } catch (e) {
    errors.value = fieldErrors(e) ?? { name: errorMessage(e) }
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent class="sm:max-w-xl">
      <DialogHeader>
        <DialogTitle>Create a template from {{ source?.name }}</DialogTitle>
        <DialogDescription>The cloud copies this boot disk{{ from === 'snapshot' ? ' as it was in the snapshot' : '' }} into a template of yours: make new machines from it on Create machine → My images. Its storage is billed while you keep it.</DialogDescription>
      </DialogHeader>
      <div v-if="done" class="flex flex-col gap-4">
        <p class="rounded-2xl bg-muted p-4 text-sm">The cloud is making <strong>{{ done }}</strong>. It shows in My templates and is ready in a few minutes.</p>
        <DialogFooter>
          <Button variant="outline" as-child><RouterLink :to="{ name: 'images.index', params: { kind: 'templates' } }" @click="open = false">Open My templates</RouterLink></Button>
          <Button @click="open = false">Done</Button>
        </DialogFooter>
      </div>
      <form v-else class="flex min-w-0 flex-col gap-4" @submit.prevent="create">
        <div class="grid gap-4 sm:grid-cols-2">
          <FormField id="ct-name" label="Name" :error="errors.name"><Input id="ct-name" v-model="form.name" class="h-10" maxlength="60" /></FormField>
          <FormField id="ct-desc" label="Description" optional><Input id="ct-desc" v-model="form.description" class="h-10" maxlength="255" /></FormField>
          <FormField id="ct-os" label="OS type" :error="errors.os_type_id" hint="How the cloud runs machines from it.">
            <Select v-model="form.osType"><SelectTrigger id="ct-os" class="data-[size=default]:h-10 w-full"><SelectValue :placeholder="osTypes ? 'Choose an OS type' : 'Loading…'" /></SelectTrigger>
              <SelectContent class="max-h-72">
                <div class="p-1"><Input v-model="osFilter" class="h-9" placeholder="Search" aria-label="Search OS types" @keydown.stop /></div>
                <SelectItem v-for="t in osShown" :key="t.id" :value="t.id">{{ t.name }}</SelectItem>
              </SelectContent></Select>
          </FormField>
          <FormField id="ct-icon" label="Shown as" hint="Its icon: matched from the OS type, or choose one.">
            <Select v-model="form.os"><SelectTrigger id="ct-icon" class="data-[size=default]:h-10 w-full"><SelectValue /></SelectTrigger>
              <SelectContent class="max-h-72"><SelectItem value="auto">Match the OS type</SelectItem><SelectItem v-for="o in osTypes?.operating_systems ?? []" :key="o.id" :value="o.id">{{ o.name }}</SelectItem></SelectContent></Select>
          </FormField>
          <FormField id="ct-user" label="Sign-in username" optional hint="As the disk's system has it (root when empty)."><Input id="ct-user" v-model="form.username" class="h-10 font-mono" placeholder="root" /></FormField>
        </div>
        <div class="flex flex-col gap-2 text-sm">
          <label class="flex items-start gap-2"><Checkbox :model-value="form.sshKey" class="mt-0.5" @update:model-value="(v) => { form.sshKey = v === true }" /><span>Takes an SSH key from the cloud <span class="block text-[12.5px] text-muted-foreground">The system runs cloud-init (or the cloud's key script).</span></span></label>
          <label class="flex items-start gap-2"><Checkbox :model-value="form.password" class="mt-0.5" @update:model-value="(v) => { form.password = v === true }" /><span>Sets a password at creation <span class="block text-[12.5px] text-muted-foreground">The system runs the cloud's password script.</span></span></label>
        </div>
        <ImageStoragePrice :org="org" :size-gb="source?.size_gb ?? null" />
        <DialogFooter>
          <Button type="button" variant="outline" @click="open = false">Cancel</Button>
          <Button type="submit" :disabled="busy || !form.name.trim() || !form.osType">{{ busy ? 'Creating…' : 'Create template' }}</Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
</template>
