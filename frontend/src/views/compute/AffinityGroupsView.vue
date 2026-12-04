<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Plus, Trash2, Waypoints } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import StatusBadge from '@/components/compute/StatusBadge.vue'
import FormField from '@/components/forms/FormField.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage, fieldErrors } from '@/lib/api'
import { affinityApi, computeApi, type AffinityGroup } from '@/lib/compute'
import { startTask } from '@/lib/tasks'
import { useAuth } from '@/stores/auth'

/** Affinity groups (CloudStack's Compute → Affinity groups): machines of a project kept apart, or together, on hosts. */
const auth = useAuth()
const org = computed(() => auth.organization!.id)
const canManage = computed(() => auth.can('resources.manage'))
const queries = useQueryClient()
const key = computed(() => ['affinity-groups', org.value])
const { data, error } = useQuery({ queryKey: key, queryFn: () => affinityApi.list(org.value), refetchInterval: (q) => (q.state.data?.data.some((g) => g.busy) ? 3000 : false) })
const { data: catalog } = useQuery({ queryKey: computed(() => ['catalog', org.value]), queryFn: () => computeApi.catalog(org.value) })
const regions = computed(() => (catalog.value?.regions ?? []).map((r) => ({ id: r.id, name: r.name })))
const regionName = (id: string) => regions.value.find((r) => r.id === id)?.name ?? '—'
const refresh = () => queries.invalidateQueries({ queryKey: key.value })

const creating = ref(false)
const form = ref({ region: '', name: '', type: 'host anti-affinity', description: '' })
const errors = ref<Record<string, string>>({})
const busy = ref(false)
async function create(): Promise<void> {
  busy.value = true
  errors.value = {}
  try {
    const g = await affinityApi.create(org.value, { region_id: form.value.region, name: form.value.name.trim(), type: form.value.type, description: form.value.description.trim() || null })
    startTask(`Creating affinity group ${g.name}`)
    creating.value = false
    await refresh()
  } catch (e) {
    errors.value = fieldErrors(e) ?? { name: errorMessage(e) }
  } finally {
    busy.value = false
  }
}
const deleting = ref<AffinityGroup | null>(null)
async function remove(): Promise<void> {
  const g = deleting.value
  if (!g) return
  try {
    await affinityApi.remove(org.value, g.id)
    startTask(`Deleting affinity group ${g.name}`)
    await refresh()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Affinity groups" description="Keep a project's machines on different hosts, so one host failing doesn't take them all, or on the same host for speed between them.">
      <template #actions><Button v-if="canManage" @click="form = { region: regions[0]?.id ?? '', name: '', type: 'host anti-affinity', description: '' }; errors = {}; creating = true"><Plus class="size-4" aria-hidden="true" />New affinity group</Button></template>
    </PageHeader>
    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!data" class="h-40 rounded-[22px]" />
    <section v-else-if="!data.data.length" class="flex flex-col items-center gap-3 rounded-[22px] border bg-card p-10 text-center">
      <span class="flex size-12 items-center justify-center rounded-2xl bg-secondary text-primary"><Waypoints class="size-6" aria-hidden="true" /></span>
      <h2 class="text-lg font-bold">No affinity groups yet</h2>
      <p class="max-w-md text-sm text-muted-foreground">Make one, then put stopped machines in it from their page (More → Change affinity).</p>
    </section>
    <section v-else class="overflow-x-auto rounded-[22px] border bg-card">
      <table class="list-table min-w-[640px]">
        <thead><tr><th>Name</th><th>Rule</th><th>Region</th><th>Machines</th><th>Status</th><th><span class="sr-only">Actions</span></th></tr></thead>
        <tbody>
          <tr v-for="g in data.data" :key="g.id">
            <td><span class="font-mono font-semibold">{{ g.name }}</span><span v-if="g.description" class="sub">{{ g.description }}</span></td>
            <td>{{ g.type_label }}</td>
            <td>{{ regionName(g.region_id) }}</td>
            <td class="tabular-nums">{{ g.machines }}</td>
            <td :title="g.failure_message ?? undefined"><StatusBadge :status="g.status" :busy="g.busy" /></td>
            <td class="w-12 text-right"><Button v-if="canManage && ['ready', 'failed'].includes(g.status)" variant="danger-ghost" size="icon-sm" :aria-label="`Delete ${g.name}`" @click="deleting = g"><Trash2 class="size-4" aria-hidden="true" /></Button></td>
          </tr>
        </tbody>
      </table>
    </section>

    <Dialog v-model:open="creating">
      <DialogContent class="sm:max-w-md">
        <DialogHeader><DialogTitle>New affinity group</DialogTitle><DialogDescription>For machines of the project you work in, in one region. Free.</DialogDescription></DialogHeader>
        <form class="flex flex-col gap-4" @submit.prevent="create">
          <FormField id="ag-region" label="Region" :error="errors.region_id">
            <Select v-model="form.region"><SelectTrigger id="ag-region" class="data-[size=default]:h-10 w-full"><SelectValue placeholder="Choose a region" /></SelectTrigger>
              <SelectContent><SelectItem v-for="r in regions" :key="r.id" :value="r.id">{{ r.name }}</SelectItem></SelectContent></Select>
          </FormField>
          <FormField id="ag-name" label="Name" :error="errors.name"><Input id="ag-name" v-model="form.name" class="h-10" maxlength="60" placeholder="web-servers" /></FormField>
          <FormField id="ag-type" label="Rule" :error="errors.type">
            <Select v-model="form.type"><SelectTrigger id="ag-type" class="data-[size=default]:h-10 w-full"><SelectValue /></SelectTrigger>
              <SelectContent><SelectItem v-for="(label, value) in data?.meta.types ?? {}" :key="value" :value="value">{{ label }}</SelectItem></SelectContent></Select>
          </FormField>
          <FormField id="ag-desc" label="Description" optional :error="errors.description"><Input id="ag-desc" v-model="form.description" class="h-10" maxlength="300" /></FormField>
          <DialogFooter>
            <Button type="button" variant="outline" @click="creating = false">Cancel</Button>
            <Button type="submit" :disabled="busy || !form.region || !form.name.trim()">{{ busy ? 'Creating…' : 'Create' }}</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
    <ConfirmDialog :open="deleting !== null" :title="deleting ? `Delete ${deleting.name}?` : ''" description="Only once no machine is in it." confirm="Delete group" destructive
      @update:open="(o: boolean) => { if (!o) deleting = null }" @confirmed="remove" />
  </div>
</template>
