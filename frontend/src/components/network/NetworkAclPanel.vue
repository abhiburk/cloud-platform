<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import { toast } from 'vue-sonner'

import StatusBadge from '@/components/compute/StatusBadge.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import AclRulesEditor from '@/components/network/AclRulesEditor.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { errorMessage } from '@/lib/api'
import { aclApi } from '@/lib/compute'
import { startTask } from '@/lib/tasks'

/**
 * A VPC tier's network ACL (docs/NETWORKING.md, VPCs): the list it uses (one of its VPC's, or a built-in default) and
 * that list's rules. Editing rules here edits the list, for every tier using it.
 */
const props = defineProps<{ org: string; networkId: string; canManage: boolean }>()
const queryClient = useQueryClient()
const key = computed(() => ['network-acl', props.org, props.networkId])
const { data: acl } = useQuery({ queryKey: key, queryFn: () => aclApi.show(props.org, props.networkId), refetchInterval: (q) => (q.state.data?.busy ? 3000 : false) })
const { data: lists } = useQuery({
  queryKey: computed(() => ['vpc-acl-lists', props.org, acl.value?.vpc_id]),
  queryFn: () => aclApi.lists(props.org, acl.value!.vpc_id),
  enabled: computed(() => !!acl.value?.vpc_id),
})
const current = computed(() => acl.value?.list?.id ?? (acl.value?.mode === 'deny_all' ? 'default_deny' : 'default_allow'))
const choice = ref('')
watch(current, (c) => { choice.value = c }, { immediate: true })
const switching = ref<string | null>(null)
const choiceName = computed(() => lists.value?.find((l) => l.id === switching.value)?.name ?? switching.value)
watch(choice, (c) => { if (c && c !== current.value) switching.value = c })
async function switchList() {
  const to = switching.value
  const name = choiceName.value
  if (!to) return
  try {
    queryClient.setQueryData(key.value, await aclApi.replace(props.org, props.networkId, to))
    startTask(`Switching the tier to ${name}`)
    await queryClient.invalidateQueries({ queryKey: ['vpc-acl-lists', props.org] })
  } catch (e) {
    toast.error(errorMessage(e))
    choice.value = current.value
  }
}
function cancelSwitch(open: boolean) {
  if (!open) {
    switching.value = null
    choice.value = current.value
  }
}
const refresh = () => Promise.all([queryClient.invalidateQueries({ queryKey: key.value }), queryClient.invalidateQueries({ queryKey: ['vpc-acl-lists', props.org] })])
const hint = computed(() => acl.value?.mode === 'rules' ? 'Rules apply in number order; traffic no rule allows is denied. The list may be shared with other tiers of the VPC.'
  : acl.value?.mode === 'deny_all' ? 'default_deny: nothing gets in or out. Switch to a list with rules to allow traffic.'
  : 'default_allow: everything gets in and out. Add a rule to give this tier a list of its own, or pick one of the VPC\'s lists.')
</script>

<template>
  <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
    <SectionHeader title="Network ACL" :hint="hint" />
    <div v-if="acl" class="flex flex-wrap items-center gap-3 rounded-2xl border bg-muted/30 p-3 text-sm">
      <span class="text-muted-foreground">ACL list</span>
      <Select v-if="canManage" v-model="choice" :disabled="acl.busy">
        <SelectTrigger class="data-[size=default]:h-9 w-full font-mono sm:w-64" aria-label="ACL list the tier uses"><SelectValue /></SelectTrigger>
        <SelectContent>
          <SelectItem v-for="l in lists ?? []" :key="l.id" :value="l.id" :disabled="!['ready', 'creating'].includes(l.status)">
            <span class="font-mono">{{ l.name }}</span><span v-if="l.built_in" class="text-muted-foreground"> · built in</span>
          </SelectItem>
        </SelectContent>
      </Select>
      <span v-else class="font-mono font-semibold">{{ acl.list?.name ?? current }}</span>
      <StatusBadge v-if="acl.busy" status="pending" busy />
      <RouterLink :to="{ name: 'vpcs.show', params: { vpc: acl.vpc_id }, query: { tab: 'acl-lists' } }" class="ml-auto text-[13px] font-semibold text-primary hover:underline">Manage the VPC's lists</RouterLink>
    </div>
    <AclRulesEditor v-if="acl && acl.mode === 'rules'" :rules="acl.rules" :can-manage="canManage" :add="(body) => aclApi.add(org, networkId, body)" :remove="(r) => aclApi.remove(org, r.id)" :update="(r, body) => aclApi.updateRule(org, r.id, body)" @changed="refresh" />
    <AclRulesEditor v-else-if="acl && acl.mode === 'allow_all'" :rules="[]" :can-manage="canManage" empty="No rules: all traffic is allowed."
      :add="(body) => aclApi.add(org, networkId, body)" :remove="(r) => aclApi.remove(org, r.id)" @changed="refresh" />

    <ConfirmDialog :open="switching !== null" :title="`Switch to ${choiceName}?`" description="The tier's traffic follows that list's rules from now on (for its machines, and its public IPs' forwarded ports)."
      confirm="Switch list" @update:open="cancelSwitch" @confirmed="switchList" />
  </section>
</template>
