<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { ChevronDown, Pencil, Plus, ShieldCheck, Trash2 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { toast } from 'vue-sonner'

import StatusBadge from '@/components/compute/StatusBadge.vue'
import FormField from '@/components/forms/FormField.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import AclRulesEditor from '@/components/network/AclRulesEditor.vue'
import EditNetworkDialog from '@/components/network/EditNetworkDialog.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { errorMessage, fieldErrors } from '@/lib/api'
import { aclApi, type NetworkAclList, type Vpc } from '@/lib/compute'
import { startTask } from '@/lib/tasks'

/** A VPC's network ACL lists (CloudStack's VPC → Network ACL lists): built-in defaults and its own lists, each with its rules and the tiers using it. */
const props = defineProps<{ org: string; vpc: Vpc; canManage: boolean }>()
const queryClient = useQueryClient()
const key = computed(() => ['vpc-acl-lists', props.org, props.vpc.id])
const { data: lists } = useQuery({ queryKey: key, queryFn: () => aclApi.lists(props.org, props.vpc.id), refetchInterval: (q) => (q.state.data?.some((l) => l.busy) ? 3000 : false) })
const open = ref<Record<string, boolean>>({})
const refresh = () => queryClient.invalidateQueries({ queryKey: key.value })

const creating = ref(false)
const form = ref({ name: '', description: '' })
const errors = ref<Record<string, string>>({})
const failure = ref('')
const saving = ref(false)
async function create() {
  saving.value = true
  errors.value = {}
  failure.value = ''
  try {
    const list = await aclApi.createList(props.org, props.vpc.id, { name: form.value.name.trim(), description: form.value.description.trim() || null })
    startTask(`Creating ACL list ${list.name}`)
    open.value[list.id] = true
    creating.value = false
    form.value = { name: '', description: '' }
    await refresh()
  } catch (e) {
    errors.value = fieldErrors(e) ?? {}
    if (!Object.keys(errors.value).length) failure.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}
const removing = ref<NetworkAclList | null>(null)
const editing = ref<NetworkAclList | null>(null)
const editOpen = ref(false)
const saveList = async (body: { name: string; description: string | null }) => { await aclApi.updateList(props.org, editing.value!.id, body); await queryClient.invalidateQueries({ queryKey: key.value }) }
async function removeList() {
  const l = removing.value
  if (!l) return
  try {
    await aclApi.deleteList(props.org, l.id)
    startTask(`Deleting ACL list ${l.name}`)
    await refresh()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
</script>

<template>
  <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
    <SectionHeader title="Network ACL lists" hint="Rules for what may enter and leave the VPC's tiers. Each tier uses one list; a list can serve several tiers.">
      <Button variant="outline" class="bg-card shadow-none" v-if="canManage && vpc.status === 'ready'" size="sm" @click="errors = {}; failure = ''; creating = true"><Plus class="size-4" aria-hidden="true" />New ACL list</Button>
    </SectionHeader>

    <article v-for="l in lists ?? []" :key="l.id" class="overflow-hidden rounded-2xl border">
      <header class="flex flex-wrap items-center gap-3 px-4 py-3" :class="l.built_in ? 'bg-muted/30' : 'bg-muted/50'">
        <span class="flex size-9 shrink-0 items-center justify-center rounded-xl bg-secondary text-primary"><ShieldCheck class="size-4" aria-hidden="true" /></span>
        <div class="min-w-0 flex-1 basis-[calc(100%-3.5rem)] sm:basis-0">
          <p class="flex flex-wrap items-center gap-2 font-mono font-semibold">{{ l.name }}<span v-if="l.built_in" class="rounded-full bg-muted px-2 py-0.5 font-sans text-[11px] font-semibold text-muted-foreground">Built in</span></p>
          <p class="text-[12.5px] text-muted-foreground">{{ l.description ?? `${l.rules.length} ${l.rules.length === 1 ? 'rule' : 'rules'}` }}
            · <template v-if="l.tiers.length">used by <template v-for="(t, i) in l.tiers" :key="t.id"><RouterLink :to="{ name: 'networks.show', params: { network: t.id } }" class="font-mono text-primary hover:underline">{{ t.name }}</RouterLink><template v-if="i < l.tiers.length - 1">, </template></template></template>
            <template v-else>no tier uses it</template></p>
        </div>
        <StatusBadge v-if="!l.built_in" :status="l.status === 'creating' ? 'creating' : l.status" :busy="l.busy" :title="l.failure_message ?? undefined" />
        <Button v-if="!l.built_in" size="sm" variant="ghost" :aria-expanded="!!open[l.id]" @click="open[l.id] = !open[l.id]">Rules<ChevronDown class="size-4 transition-transform" :class="open[l.id] ? 'rotate-180' : ''" aria-hidden="true" /></Button>
        <Button v-if="canManage && !l.built_in && l.status === 'ready'" variant="ghost" size="icon-sm" :aria-label="`Edit ACL list ${l.name}`" @click="editing = l; editOpen = true"><Pencil class="size-4" aria-hidden="true" /></Button>
        <Button variant="danger-ghost" size="icon-sm" v-if="canManage && !l.built_in && l.status === 'ready'" :disabled="l.tiers.length > 0"
          :title="l.tiers.length ? 'Switch its tiers to another list first' : undefined" :aria-label="`Delete ACL list ${l.name}`" @click="removing = l"><Trash2 class="size-4" aria-hidden="true" /></Button>
      </header>
      <div v-if="open[l.id] && !l.built_in" class="border-t p-4 [--card-pad:1rem]">
        <AclRulesEditor :rules="l.rules" :can-manage="canManage && ['creating', 'ready'].includes(l.status)" :add="(body) => aclApi.addToList(org, l.id, body)" :remove="(r) => aclApi.remove(org, r.id)" :update="(r, body) => aclApi.updateRule(org, r.id, body)" @changed="refresh" />
      </div>
    </article>

    <Dialog v-model:open="creating">
      <DialogContent class="sm:max-w-md">
        <DialogHeader><DialogTitle>New ACL list in {{ vpc.name }}</DialogTitle>
          <DialogDescription>It starts with one rule allowing all outbound traffic. Add rules for what may come in, then switch tiers to it.</DialogDescription></DialogHeader>
        <form class="flex flex-col gap-4" @submit.prevent="create">
          <p v-if="failure" class="rounded-xl bg-destructive/10 p-3 text-[13px] text-destructive" role="alert">{{ failure }}</p>
          <FormField id="acl-list-name" label="Name" :error="errors.name"><Input id="acl-list-name" v-model="form.name" class="h-10 font-mono" placeholder="web-in" spellcheck="false" /></FormField>
          <FormField id="acl-list-description" label="Description" :error="errors.description" optional><Input id="acl-list-description" v-model="form.description" class="h-10" placeholder="HTTPS from anywhere, SSH from the office" /></FormField>
          <DialogFooter>
            <Button type="button" variant="outline" @click="creating = false">Cancel</Button>
            <Button type="submit" :disabled="saving || !form.name.trim()">{{ saving ? 'Creating…' : 'Create list' }}</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
    <ConfirmDialog :open="removing !== null" :title="removing ? `Delete ACL list ${removing.name}?` : ''" description="The list and its rules are deleted. No tier uses it."
      confirm="Delete list" destructive @update:open="(o: boolean) => { if (!o) removing = null }" @confirmed="removeList" />
    <EditNetworkDialog v-model:open="editOpen" what="ACL list" :name="editing?.name ?? ''" :description="editing?.description ?? null" :cidr="null" :save="saveList" />
  </section>
</template>
