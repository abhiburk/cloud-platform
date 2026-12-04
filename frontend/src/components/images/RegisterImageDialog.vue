<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, ref, watch } from 'vue'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import ImageStoragePrice from '@/components/images/ImageStoragePrice.vue'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { errorMessage, fieldErrors } from '@/lib/api'
import { computeApi, imagesApi, uploadImageFile } from '@/lib/compute'
import { startTask } from '@/lib/tasks'

/**
 * Register a template or ISO (CloudStack's Register template / ISO from URL, or Upload from local): from an address the
 * cloud downloads, or a file the browser sends straight to the cloud's storage.
 */
const props = defineProps<{ org: string; kind: 'template' | 'iso'; source: 'url' | 'upload'; formats: string[] }>()
const open = defineModel<boolean>('open', { required: true })
const queries = useQueryClient()
const what = computed(() => (props.kind === 'iso' ? 'ISO' : 'template'))
const { data: catalog } = useQuery({ queryKey: computed(() => ['catalog', props.org]), queryFn: () => computeApi.catalog(props.org), enabled: open })
const regions = computed(() => catalog.value?.regions ?? [])
const blank = () => ({ region: regions.value[0]?.id ?? '', name: '', description: '', osType: '', os: 'auto', format: 'QCOW2', url: '', checksum: '', password: false, sshKey: true, username: '' })
const form = ref(blank())
watch(open, (o) => { if (o) { form.value = blank(); errors.value = {}; file.value = null; progress.value = null } })
watch(regions, (r) => { form.value.region ||= r[0]?.id ?? '' })
const { data: osTypes } = useQuery({ queryKey: computed(() => ['os-types', props.org, form.value.region]), queryFn: () => imagesApi.osTypes(props.org, form.value.region),
  enabled: computed(() => open.value && !!form.value.region), staleTime: 60 * 60 * 1000 })
const osFilter = ref('')
const osShown = computed(() => (osTypes.value?.data ?? []).filter((t) => t.name.toLowerCase().includes(osFilter.value.toLowerCase())).slice(0, 200))
const file = ref<File | null>(null)
const progress = ref<number | null>(null)
const errors = ref<Record<string, string>>({})
const busy = ref(false)
async function submit(): Promise<void> {
  busy.value = true
  errors.value = {}
  const f = form.value
  try {
    const made = await imagesApi.register(props.org, { kind: props.kind, region_id: f.region, name: f.name.trim(), description: f.description.trim() || null, os_type_id: f.osType,
      format: props.kind === 'template' ? f.format : null, url: props.source === 'url' ? f.url.trim() : null, checksum: f.checksum.trim() || null,
      password_enabled: f.password, ssh_key_enabled: f.sshKey, default_username: f.username.trim() || null, operating_system_id: f.os === 'auto' ? null : f.os })
    if (props.source === 'upload' && made.upload && file.value) {
      progress.value = 0
      await uploadImageFile(made.upload, file.value, (p) => { progress.value = p })
      toast.success(`Uploaded ${made.name}. The cloud prepares it now.`)
    } else {
      startTask(`Registering ${what.value} ${made.name}`)
    }
    await queries.invalidateQueries({ queryKey: ['private-images', props.org] })
    open.value = false
  } catch (e) {
    errors.value = fieldErrors(e) ?? { name: errorMessage(e) }
    progress.value = null
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent class="sm:max-w-xl">
      <DialogHeader>
        <DialogTitle>{{ source === 'url' ? `Register ${what} from URL` : `Upload ${what} from your computer` }}</DialogTitle>
        <DialogDescription>{{ source === 'url' ? `The cloud downloads it from the address; it's ready once downloaded.` : `Your browser sends the file straight to the cloud's storage; keep this window open until it's done.` }}
          It's yours: only your organization can make machines from it.</DialogDescription>
      </DialogHeader>
      <form class="flex min-w-0 flex-col gap-4" @submit.prevent="submit">
        <div class="grid gap-4 sm:grid-cols-2">
          <FormField id="ri-name" label="Name" :error="errors.name"><Input id="ri-name" v-model="form.name" class="h-10" maxlength="60" /></FormField>
          <FormField id="ri-region" label="Region" :error="errors.region_id">
            <Select v-model="form.region"><SelectTrigger id="ri-region" class="data-[size=default]:h-10 w-full"><SelectValue placeholder="Choose a region" /></SelectTrigger>
              <SelectContent><SelectItem v-for="r in regions" :key="r.id" :value="r.id">{{ r.name }}</SelectItem></SelectContent></Select>
          </FormField>
        </div>
        <FormField id="ri-desc" label="Description" optional :error="errors.description"><Input id="ri-desc" v-model="form.description" class="h-10" maxlength="255" /></FormField>
        <FormField v-if="source === 'url'" id="ri-url" label="URL" :error="errors.url" :hint="kind === 'iso' ? 'An http(s) address of the .iso file.' : 'An http(s) address of the disk image (e.g. a .qcow2).'">
          <Input id="ri-url" v-model="form.url" class="h-10 font-mono" type="url" placeholder="https://" spellcheck="false" />
        </FormField>
        <FormField v-else id="ri-file" label="File" :error="errors.file">
          <Input id="ri-file" type="file" class="h-10" :accept="kind === 'iso' ? '.iso' : '.qcow2,.img,.raw,.vhd,.vhdx,.ova,.vmdk'" @change="(e: Event) => { file = (e.target as HTMLInputElement).files?.[0] ?? null }" />
        </FormField>
        <div class="grid gap-4 sm:grid-cols-2">
          <FormField id="ri-os" label="OS type" :error="errors.os_type_id" hint="How the cloud runs it.">
            <Select v-model="form.osType"><SelectTrigger id="ri-os" class="data-[size=default]:h-10 w-full"><SelectValue :placeholder="osTypes ? 'Choose an OS type' : 'Loading…'" /></SelectTrigger>
              <SelectContent class="max-h-72">
                <div class="p-1"><Input v-model="osFilter" class="h-9" placeholder="Search" aria-label="Search OS types" @keydown.stop /></div>
                <SelectItem v-for="t in osShown" :key="t.id" :value="t.id">{{ t.name }}</SelectItem>
              </SelectContent></Select>
          </FormField>
          <FormField id="ri-icon" label="Shown as" hint="Its icon: matched from the OS type, or choose one.">
            <Select v-model="form.os"><SelectTrigger id="ri-icon" class="data-[size=default]:h-10 w-full"><SelectValue /></SelectTrigger>
              <SelectContent class="max-h-72"><SelectItem value="auto">Match the OS type</SelectItem><SelectItem v-for="o in osTypes?.operating_systems ?? []" :key="o.id" :value="o.id">{{ o.name }}</SelectItem></SelectContent></Select>
          </FormField>
          <FormField v-if="kind === 'template'" id="ri-format" label="Format" :error="errors.format">
            <Select v-model="form.format"><SelectTrigger id="ri-format" class="data-[size=default]:h-10 w-full"><SelectValue /></SelectTrigger>
              <SelectContent><SelectItem v-for="f in formats" :key="f" :value="f">{{ f }}</SelectItem></SelectContent></Select>
          </FormField>
          <FormField id="ri-checksum" label="Checksum" optional :error="errors.checksum" hint="The file's MD5 or {SHA-256}…, to check it."><Input id="ri-checksum" v-model="form.checksum" class="h-10 font-mono" /></FormField>
          <FormField v-if="kind === 'template'" id="ri-user" label="Sign-in username" optional :error="errors.default_username" hint="As the template's image sets it (root when empty)."><Input id="ri-user" v-model="form.username" class="h-10 font-mono" placeholder="root" /></FormField>
        </div>
        <div v-if="kind === 'template'" class="flex flex-col gap-2 text-sm">
          <label class="flex items-start gap-2"><Checkbox :model-value="form.sshKey" class="mt-0.5" @update:model-value="(v) => { form.sshKey = v === true }" /><span>Takes an SSH key from the cloud <span class="block text-[12.5px] text-muted-foreground">The image runs cloud-init (or the cloud's key script).</span></span></label>
          <label class="flex items-start gap-2"><Checkbox :model-value="form.password" class="mt-0.5" @update:model-value="(v) => { form.password = v === true }" /><span>Sets a password at creation <span class="block text-[12.5px] text-muted-foreground">The image runs the cloud's password script.</span></span></label>
        </div>
        <ImageStoragePrice :org="org" />
        <div v-if="progress !== null" class="flex flex-col gap-1" aria-live="polite">
          <div class="h-2 overflow-hidden rounded-full bg-muted"><div class="h-full bg-primary transition-all" :style="{ width: `${progress}%` }" /></div>
          <p class="text-[12.5px] text-muted-foreground">Uploading… {{ progress }}%</p>
        </div>
        <DialogFooter>
          <Button type="button" variant="outline" :disabled="busy && progress !== null" @click="open = false">Cancel</Button>
          <Button type="submit" :disabled="busy || !form.name.trim() || !form.region || !form.osType || (source === 'url' ? !form.url.trim() : !file)">
            {{ busy ? (progress !== null ? 'Uploading…' : 'Registering…') : source === 'url' ? 'Register' : 'Upload' }}</Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
</template>
