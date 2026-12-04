<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Plus, Trash2, UserRound } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { toast } from 'vue-sonner'

import StatusBadge from '@/components/compute/StatusBadge.vue'
import FormField from '@/components/forms/FormField.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage, fieldErrors } from '@/lib/api'
import { computeApi, remoteVpnApi, type VpnUser } from '@/lib/compute'
import { useAuth } from '@/stores/auth'
import { startTask } from '@/lib/tasks'

/** VPN users (CloudStack's Network → VPN users) and where remote access VPN is on. A user signs in to every remote access VPN of its region. */
const auth = useAuth()
const org = computed(() => auth.organization!.id)
const canManage = computed(() => auth.can('resources.manage'))
const queryClient = useQueryClient()
const { data: users, error } = useQuery({ queryKey: computed(() => ['vpn-users', org.value]), queryFn: () => remoteVpnApi.users(org.value), refetchInterval: (q) => (q.state.data?.some((u) => u.busy) ? 3000 : false) })
const { data: vpns } = useQuery({ queryKey: computed(() => ['remote-vpns', org.value]), queryFn: () => remoteVpnApi.all(org.value) })
const { data: catalog } = useQuery({ queryKey: computed(() => ['catalog', org.value]), queryFn: () => computeApi.catalog(org.value) })
const regions = computed(() => (catalog.value?.regions ?? []).map((r) => ({ id: r.id, name: r.name })))
const regionName = (id: string) => regions.value.find((r) => r.id === id)?.name ?? '—'
const refresh = () => queryClient.invalidateQueries({ queryKey: ['vpn-users', org.value] })

const adding = ref(false)
const form = ref({ region: '', username: '', password: '' })
const errors = ref<Record<string, string>>({})
const failure = ref('')
const busy = ref(false)
async function add() {
  busy.value = true
  errors.value = {}
  failure.value = ''
  try {
    const u = await remoteVpnApi.addUser(org.value, { region_id: form.value.region, username: form.value.username.trim(), password: form.value.password })
    startTask(`Adding VPN user ${u.username}`)
    adding.value = false
    await refresh()
  } catch (e) {
    errors.value = fieldErrors(e) ?? {}
    if (!Object.keys(errors.value).length) failure.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
const removing = ref<VpnUser | null>(null)
async function remove() {
  const u = removing.value
  if (!u) return
  try {
    await remoteVpnApi.removeUser(org.value, u.id)
    startTask(`Removing VPN user ${u.username}`)
    await refresh()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="VPN users" description="People who connect to your networks with remote access VPN (L2TP/IPsec). A user signs in to every remote access VPN in their region.">
      <template #actions><Button v-if="canManage && vpns?.meta.offered" @click="form = { region: regions[0]?.id ?? '', username: '', password: '' }; errors = {}; failure = ''; adding = true"><Plus class="size-4" aria-hidden="true" />Add VPN user</Button></template>
    </PageHeader>
    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!users || !vpns" class="h-40 rounded-[22px]" />
    <section v-else-if="!vpns.meta.offered" class="rounded-[22px] border bg-card p-6 text-sm text-muted-foreground">Remote access VPN isn't offered yet.</section>
    <template v-else>
      <section v-if="!users.length" class="flex flex-col items-center gap-3 rounded-[22px] border bg-card p-10 text-center">
        <span class="flex size-12 items-center justify-center rounded-2xl bg-secondary text-primary"><UserRound class="size-6" aria-hidden="true" /></span>
        <h2 class="text-lg font-bold">No VPN users yet</h2>
        <p class="max-w-md text-sm text-muted-foreground">Add one for each person who connects. Turn on remote access VPN on a network or VPC too.</p>
      </section>
      <section v-else class="overflow-x-auto rounded-[22px] border bg-card">
        <table class="list-table min-w-[560px]">
          <thead><tr><th>User name</th><th>Region</th><th>Status</th><th><span class="sr-only">Actions</span></th></tr></thead>
          <tbody>
            <tr v-for="u in users" :key="u.id">
              <td class="font-mono font-semibold">{{ u.username }}</td>
              <td>{{ regionName(u.region_id) }}</td>
              <td :title="u.failure_message ?? undefined"><StatusBadge :status="u.status === 'adding' ? 'creating' : u.status === 'removing' ? 'deleting' : u.status" :busy="u.busy" /></td>
              <td class="w-12 text-right"><Button v-if="canManage && ['active', 'failed'].includes(u.status)" variant="danger-ghost" size="icon-sm" :aria-label="`Remove ${u.username}`" @click="removing = u"><Trash2 class="size-4" aria-hidden="true" /></Button></td>
            </tr>
          </tbody>
        </table>
      </section>

      <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
        <SectionHeader title="Where remote access VPN is on" hint="Turn it on from a network's Overview or a VPC's VPN tab; the server address and pre-shared key are there." />
        <p v-if="!vpns.data.length" class="text-sm text-muted-foreground">Nowhere yet.</p>
        <div v-else class="table-bleed">
          <table class="list-table min-w-[560px]">
            <thead><tr><th>On</th><th>Server</th><th>Client addresses</th><th>Status</th></tr></thead>
            <tbody>
              <tr v-for="v in vpns.data" :key="v.id">
                <td><RouterLink :to="v.on.kind === 'vpc' ? { name: 'vpcs.show', params: { vpc: v.on.id }, query: { tab: 'vpn' } } : { name: 'networks.show', params: { network: v.on.id } }" class="font-mono font-semibold hover:underline">{{ v.on.name }}</RouterLink><span class="sub">{{ v.on.kind === 'vpc' ? 'VPC' : 'Network' }} · {{ v.on.region }}</span></td>
                <td class="font-mono">{{ v.public_ip ?? '—' }}</td>
                <td class="font-mono">{{ v.ip_range ?? '—' }}</td>
                <td><StatusBadge :status="v.status" :busy="v.busy" /></td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>
    </template>

    <Dialog v-model:open="adding">
      <DialogContent class="sm:max-w-md">
        <DialogHeader><DialogTitle>Add a VPN user</DialogTitle><DialogDescription>They sign in with this name and password, plus the VPN's pre-shared key. The password isn't shown again.</DialogDescription></DialogHeader>
        <form class="flex flex-col gap-4" @submit.prevent="add">
          <p v-if="failure" class="rounded-xl bg-destructive/10 p-3 text-[13px] text-destructive" role="alert">{{ failure }}</p>
          <FormField id="vpnu-region" label="Region" :error="errors.region_id">
            <Select v-model="form.region"><SelectTrigger id="vpnu-region" class="data-[size=default]:h-10 w-full"><SelectValue placeholder="Choose a region" /></SelectTrigger>
              <SelectContent><SelectItem v-for="r in regions" :key="r.id" :value="r.id">{{ r.name }}</SelectItem></SelectContent></Select>
          </FormField>
          <FormField id="vpnu-name" label="User name" :error="errors.username"><Input id="vpnu-name" v-model="form.username" class="h-10 font-mono" autocomplete="off" spellcheck="false" /></FormField>
          <FormField id="vpnu-password" label="Password" :error="errors.password" hint="At least 8 characters, no spaces or double quotes."><Input id="vpnu-password" v-model="form.password" type="password" class="h-10" autocomplete="new-password" /></FormField>
          <DialogFooter>
            <Button type="button" variant="outline" @click="adding = false">Cancel</Button>
            <Button type="submit" :disabled="busy || !form.region || !form.username.trim() || form.password.length < 8">{{ busy ? 'Adding…' : 'Add VPN user' }}</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
    <ConfirmDialog :open="removing !== null" :title="removing ? `Remove ${removing.username}?` : ''" description="They can no longer connect to your remote access VPNs." confirm="Remove user" destructive
      @update:open="(o: boolean) => { if (!o) removing = null }" @confirmed="remove" />
  </div>
</template>
