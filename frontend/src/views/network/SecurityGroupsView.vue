<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Plus, ShieldCheck, Trash2 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { toast } from 'vue-sonner'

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
import { computeApi, securityGroupApi, type SecurityGroup } from '@/lib/compute'
import { useAuth } from '@/stores/auth'

/** Security groups (CloudStack's Network → Security groups): firewalls for machines on security-group networks. */
const auth = useAuth()
const org = computed(() => auth.organization!.id)
const canManage = computed(() => auth.can('resources.manage'))
const queries = useQueryClient()
const key = computed(() => ['security-groups', org.value])
const { data: groups, error } = useQuery({ queryKey: key, queryFn: () => securityGroupApi.list(org.value) })
const { data: catalog } = useQuery({ queryKey: computed(() => ['catalog', org.value]), queryFn: () => computeApi.catalog(org.value) })
const regions = computed(() => (catalog.value?.regions ?? []).map((r) => ({ id: r.id, name: r.name })))
const regionName = (id: string) => regions.value.find((r) => r.id === id)?.name ?? '—'
const count = (g: SecurityGroup, d: 'ingress' | 'egress') => g.rules.filter((r) => r.direction === d && r.status !== 'deleted').length

const creating = ref(false)
const form = ref({ region: '', name: '', description: '' })
const errors = ref<Record<string, string>>({})
const busy = ref(false)
async function create(): Promise<void> {
  busy.value = true
  errors.value = {}
  try {
    const g = await securityGroupApi.create(org.value, { region_id: form.value.region, name: form.value.name.trim(), description: form.value.description.trim() || null })
    toast.success(`Created security group ${g.name}`)
    creating.value = false
    await queries.invalidateQueries({ queryKey: key.value })
  } catch (e) {
    errors.value = fieldErrors(e) ?? { name: errorMessage(e) }
  } finally {
    busy.value = false
  }
}
const deleting = ref<SecurityGroup | null>(null)
async function remove(): Promise<void> {
  if (!deleting.value) return
  try {
    await securityGroupApi.remove(org.value, deleting.value.id)
    toast.success(`Deleted security group ${deleting.value.name}`)
    await queries.invalidateQueries({ queryKey: key.value })
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Security groups" description="Firewalls for machines on security-group networks: what may reach them, and what they may reach. A machine in none is in the cloud's default group.">
      <template #actions><Button v-if="canManage" @click="form = { region: regions[0]?.id ?? '', name: '', description: '' }; errors = {}; creating = true"><Plus class="size-4" aria-hidden="true" />New security group</Button></template>
    </PageHeader>
    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!groups" class="h-40 rounded-[22px]" />
    <section v-else-if="!groups.length" class="flex flex-col items-center gap-3 rounded-[22px] border bg-card p-10 text-center">
      <span class="flex size-12 items-center justify-center rounded-2xl bg-secondary text-primary"><ShieldCheck class="size-6" aria-hidden="true" /></span>
      <h2 class="text-lg font-bold">No security groups yet</h2>
      <p class="max-w-md text-sm text-muted-foreground">Make one, add its rules, then choose it for machines on a security-group network (when you create them, or while they're stopped).</p>
    </section>
    <section v-else class="overflow-x-auto rounded-[22px] border bg-card">
      <table class="list-table min-w-[640px]">
        <thead><tr><th>Name</th><th>Region</th><th>Ingress rules</th><th>Egress rules</th><th>Machines</th><th><span class="sr-only">Actions</span></th></tr></thead>
        <tbody>
          <tr v-for="g in groups" :key="g.id">
            <td><RouterLink :to="{ name: 'security-groups.show', params: { securityGroup: g.id } }" class="font-mono font-semibold hover:underline">{{ g.name }}</RouterLink><span v-if="g.description" class="sub">{{ g.description }}</span></td>
            <td>{{ regionName(g.region_id) }}</td>
            <td class="tabular-nums">{{ count(g, 'ingress') }}</td>
            <td class="tabular-nums">{{ count(g, 'egress') }}</td>
            <td class="tabular-nums">{{ g.machines }}</td>
            <td class="w-12 text-right"><Button v-if="canManage" variant="danger-ghost" size="icon-sm" :aria-label="`Delete ${g.name}`" @click="deleting = g"><Trash2 class="size-4" aria-hidden="true" /></Button></td>
          </tr>
        </tbody>
      </table>
    </section>

    <Dialog v-model:open="creating">
      <DialogContent class="sm:max-w-md">
        <DialogHeader><DialogTitle>New security group</DialogTitle><DialogDescription>For machines of the project you work in, in one region. Free.</DialogDescription></DialogHeader>
        <form class="flex flex-col gap-4" @submit.prevent="create">
          <FormField id="sgc-region" label="Region" :error="errors.region_id">
            <Select v-model="form.region"><SelectTrigger id="sgc-region" class="data-[size=default]:h-10 w-full"><SelectValue placeholder="Choose a region" /></SelectTrigger>
              <SelectContent><SelectItem v-for="r in regions" :key="r.id" :value="r.id">{{ r.name }}</SelectItem></SelectContent></Select>
          </FormField>
          <FormField id="sgc-name" label="Name" :error="errors.name"><Input id="sgc-name" v-model="form.name" class="h-10" maxlength="60" placeholder="web-servers" /></FormField>
          <FormField id="sgc-desc" label="Description" optional :error="errors.description"><Input id="sgc-desc" v-model="form.description" class="h-10" maxlength="255" /></FormField>
          <DialogFooter>
            <Button type="button" variant="outline" @click="creating = false">Cancel</Button>
            <Button type="submit" :disabled="busy || !form.region || !form.name.trim()">{{ busy ? 'Creating…' : 'Create' }}</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
    <ConfirmDialog :open="deleting !== null" :title="deleting ? `Delete ${deleting.name}?` : ''" description="Only once no machine is in it. Its rules go with it." confirm="Delete group" destructive
      @update:open="(o: boolean) => { if (!o) deleting = null }" @confirmed="remove" />
  </div>
</template>
