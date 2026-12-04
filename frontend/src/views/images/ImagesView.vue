<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Disc3, Link2, Pencil, Trash2, Upload } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { toast } from 'vue-sonner'

import StatusBadge from '@/components/compute/StatusBadge.vue'
import FormField from '@/components/forms/FormField.vue'
import RegisterImageDialog from '@/components/images/RegisterImageDialog.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage, fieldErrors } from '@/lib/api'
import { computeApi, imagesApi, rateText, type PrivateImage } from '@/lib/compute'
import { dateText } from '@/lib/dates'
import { useAuth } from '@/stores/auth'

/** My templates / My ISOs (CloudStack's Images): the organization's own, to make machines from (docs/IMAGES.md). */
const auth = useAuth()
const route = useRoute()
const org = computed(() => auth.organization!.id)
const canManage = computed(() => auth.can('resources.manage'))
const kind = computed<'template' | 'iso'>(() => (route.params.kind === 'isos' ? 'iso' : 'template'))
const what = computed(() => (kind.value === 'iso' ? 'ISO' : 'template'))
const queries = useQueryClient()
const key = computed(() => ['private-images', org.value, kind.value])
const { data, error } = useQuery({ queryKey: key, queryFn: () => imagesApi.list(org.value, { kind: kind.value }), refetchInterval: (q) => (q.state.data?.data.some((i) => i.busy) ? 5000 : false) })
const { data: catalog } = useQuery({ queryKey: computed(() => ['catalog', org.value]), queryFn: () => computeApi.catalog(org.value) })
const regionName = (id: string) => catalog.value?.regions.find((r) => r.id === id)?.name ?? '—'

const registering = ref(false)
const source = ref<'url' | 'upload'>('url')
const start = (s: 'url' | 'upload') => { source.value = s; registering.value = true }

const editing = ref<PrivateImage | null>(null)
const editForm = ref({ name: '', description: '', osType: '', os: 'auto' })
const editErrors = ref<Record<string, string>>({})
const busy = ref(false)
const { data: osTypes } = useQuery({ queryKey: computed(() => ['os-types', org.value, editing.value?.region_id]), queryFn: () => imagesApi.osTypes(org.value, editing.value!.region_id),
  enabled: computed(() => !!editing.value), staleTime: 60 * 60 * 1000 })
watch(editing, (i) => { if (i) { editForm.value = { name: i.name, description: i.description ?? '', osType: i.os_type_id ?? '', os: i.operating_system_id ?? 'auto' }; editErrors.value = {} } })
async function save(): Promise<void> {
  if (!editing.value) return
  busy.value = true
  try {
    await imagesApi.update(org.value, editing.value.id, { name: editForm.value.name.trim(), description: editForm.value.description.trim() || null, os_type_id: editForm.value.osType,
      operating_system_id: editForm.value.os === 'auto' ? null : editForm.value.os })
    toast.success(`Updated ${editForm.value.name.trim()}`)
    editing.value = null
    await queries.invalidateQueries({ queryKey: key.value })
  } catch (e) {
    editErrors.value = fieldErrors(e) ?? { name: errorMessage(e) }
  } finally {
    busy.value = false
  }
}
const deleting = ref<PrivateImage | null>(null)
async function remove(): Promise<void> {
  if (!deleting.value) return
  try {
    await imagesApi.remove(org.value, deleting.value.id)
    toast.success(`Deleted ${deleting.value.name}`)
    await queries.invalidateQueries({ queryKey: key.value })
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader :title="kind === 'iso' ? 'My ISOs' : 'My templates'"
      :description="kind === 'iso' ? 'Your own installer ISOs: make a machine that boots from one, or attach one to a machine.' : 'Your own machine images: make machines from them on Create machine → My images.'">
      <template v-if="canManage" #actions>
        <!-- Phones: icons only (the title keeps its room); their names are their labels. -->
        <Button variant="outline" class="bg-card shadow-none max-sm:size-9 max-sm:px-0" aria-label="Upload from computer" @click="start('upload')"><Upload class="size-4" aria-hidden="true" /><span class="hidden sm:inline">Upload from computer</span></Button>
        <Button class="max-sm:size-9 max-sm:px-0" aria-label="Register from URL" @click="start('url')"><Link2 class="size-4" aria-hidden="true" /><span class="hidden sm:inline">Register from URL</span></Button>
      </template>
    </PageHeader>
    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!data" class="h-40 rounded-[22px]" />
    <section v-else-if="!data.data.length" class="flex flex-col items-center gap-3 rounded-[22px] border bg-card p-10 text-center">
      <span class="flex size-12 items-center justify-center rounded-2xl bg-secondary text-primary"><Disc3 class="size-6" aria-hidden="true" /></span>
      <h2 class="text-lg font-bold">No {{ what }}s yet</h2>
      <p class="max-w-md text-sm text-muted-foreground">Register one from a URL the cloud downloads, or upload the file from your computer.</p>
    </section>
    <section v-else class="overflow-x-auto rounded-[22px] border bg-card">
      <table class="list-table min-w-[760px]">
        <thead><tr><th>Name</th><th>Region</th><th>OS type</th><th class="text-right">Size</th><th>Status</th><th><span class="sr-only">Actions</span></th></tr></thead>
        <tbody>
          <tr v-for="i in data.data" :key="i.id">
            <td><span class="flex items-center gap-3"><img v-if="i.icon_url" :src="i.icon_url" alt="" class="size-8 shrink-0 rounded-lg object-contain" />
              <span v-else class="flex size-8 shrink-0 items-center justify-center rounded-lg bg-secondary text-primary"><Disc3 class="size-4" aria-hidden="true" /></span>
              <span class="min-w-0"><span class="block font-semibold">{{ i.name }}</span><span class="sub">{{ i.description ?? (i.format ? `${i.format} · ` : '') + `added ${dateText(i.created_at)}` }}</span></span></span></td>
            <td>{{ regionName(i.region_id) }}</td>
            <td class="text-[13px]">{{ i.os_name ?? '—' }}</td>
            <td class="text-right font-mono">{{ i.size_gb ? `${i.size_gb} GB` : '—' }}</td>
            <td :title="i.failure_message ?? undefined"><StatusBadge :status="i.status" :busy="i.busy" /><span v-if="i.status === 'registering' && i.source === 'upload'" class="sub">Waiting for the file</span></td>
            <td class="w-24 text-right whitespace-nowrap">
              <template v-if="canManage">
                <Button v-if="i.status !== 'failed'" variant="ghost" size="icon-sm" :aria-label="`Edit ${i.name}`" @click="editing = i"><Pencil class="size-4" aria-hidden="true" /></Button>
                <Button variant="danger-ghost" size="icon-sm" :aria-label="`Delete ${i.name}`" @click="deleting = i"><Trash2 class="size-4" aria-hidden="true" /></Button>
              </template>
            </td>
          </tr>
        </tbody>
      </table>
    </section>
    <p v-if="data?.meta.billed" class="text-[13px] text-muted-foreground">Their storage is billed per GB-hour, from when one is ready until you delete it<template v-if="data.meta.per_gb"> ({{ rateText(data.meta.per_gb, 'GB') }})</template>, plus tax.</p>
    <p v-else-if="data" class="text-[13px] text-muted-foreground">Keeping templates and ISOs is free.</p>

    <RegisterImageDialog v-model:open="registering" :org="org" :kind="kind" :source="source" :formats="data?.meta.formats ?? ['QCOW2']" />
    <Dialog :open="editing !== null" @update:open="(o: boolean) => { if (!o) editing = null }">
      <DialogContent class="sm:max-w-md">
        <DialogHeader><DialogTitle>Edit {{ what }}</DialogTitle><DialogDescription>Its name, description and OS type, here and in the cloud.</DialogDescription></DialogHeader>
        <form class="flex flex-col gap-4" @submit.prevent="save">
          <FormField id="ie-name" label="Name" :error="editErrors.name"><Input id="ie-name" v-model="editForm.name" class="h-10" maxlength="60" /></FormField>
          <FormField id="ie-desc" label="Description" optional><Input id="ie-desc" v-model="editForm.description" class="h-10" maxlength="255" /></FormField>
          <FormField id="ie-os" label="OS type" :error="editErrors.os_type_id">
            <Select v-model="editForm.osType"><SelectTrigger id="ie-os" class="data-[size=default]:h-10 w-full"><SelectValue :placeholder="osTypes ? 'Choose' : 'Loading…'" /></SelectTrigger>
              <SelectContent class="max-h-72"><SelectItem v-for="t in osTypes?.data ?? []" :key="t.id" :value="t.id">{{ t.name }}</SelectItem></SelectContent></Select>
          </FormField>
          <FormField id="ie-icon" label="Shown as" hint="Its icon: matched from the OS type, or choose one.">
            <Select v-model="editForm.os"><SelectTrigger id="ie-icon" class="data-[size=default]:h-10 w-full"><SelectValue /></SelectTrigger>
              <SelectContent class="max-h-72"><SelectItem value="auto">Match the OS type</SelectItem><SelectItem v-for="o in osTypes?.operating_systems ?? []" :key="o.id" :value="o.id">{{ o.name }}</SelectItem></SelectContent></Select>
          </FormField>
          <DialogFooter>
            <Button type="button" variant="outline" @click="editing = null">Cancel</Button>
            <Button type="submit" :disabled="busy || !editForm.name.trim() || !editForm.osType">{{ busy ? 'Saving…' : 'Save' }}</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
    <ConfirmDialog :open="deleting !== null" :title="deleting ? `Delete ${deleting.name}?` : ''" :description="`Machines made from it keep running; new ones can't be made from it. Its charges stop.`"
      confirm="Delete" destructive @update:open="(o: boolean) => { if (!o) deleting = null }" @confirmed="remove" />
  </div>
</template>
