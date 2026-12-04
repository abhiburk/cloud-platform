<script setup lang="ts">
import SearchBox from '@/components/compute/SearchBox.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import { dateTimeText } from '@/lib/dates'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { KeyRound, Plus, Trash2 } from 'lucide-vue-next'
import { useRoute } from 'vue-router'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import AddSshKeyDialog from '@/components/compute/AddSshKeyDialog.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { matches } from '@/lib/search'
import { computeApi, type SshKey } from '@/lib/compute'
import { useProjects } from '@/lib/projects'
import { useAuth } from '@/stores/auth'

/** The organization's SSH keys. Removing one doesn't touch machines that already have it. */
const auth = useAuth()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
const canManage = computed(() => auth.can('resources.manage'))
// In a project: the keys its machines can use (the organization's and its own); under "All projects": every key.
const { currentId } = useProjects(computed(() => org.value))
const { data: keys, error } = useQuery({ queryKey: computed(() => ['ssh-keys', org.value, currentId.value ?? '']), queryFn: () => computeApi.sshKeys(org.value, currentId.value ?? undefined) })
const search = ref('')
const shown = computed(() => (keys.value ?? []).filter((k) => matches(search.value, k.name, k.type, k.fingerprint, k.project?.name ?? 'All projects')))

// Quick create opens the form at once (?add=1).
const adding = ref(useRoute().query.add === '1')
const removing = ref<SshKey | null>(null)
const confirmOpen = ref(false)   // separate from `removing`: the dialog closes before its confirm handler runs

function added(key: SshKey): void {
  queries.setQueryData(['ssh-keys', org.value, currentId.value ?? ''], [...(keys.value ?? []), key].sort((a, b) => a.name.localeCompare(b.name)))
  toast.success(`Added ${key.name}`)
}
async function remove(): Promise<void> {
  const key = removing.value
  if (!key) return
  try {
    await computeApi.deleteSshKey(org.value, key.id)
    queries.setQueryData(['ssh-keys', org.value, currentId.value ?? ''], (keys.value ?? []).filter((k) => k.id !== key.id))
    toast.success(`Removed ${key.name}`)
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="SSH keys">
      <template #description><span>Public keys you can put on new machines to sign in without a password.</span></template>
      <template #actions>
        <Button v-if="canManage" @click="adding = true"><Plus class="size-4" aria-hidden="true" /><span class="hidden sm:inline">Add SSH key</span><span class="sm:hidden">Add</span></Button>
      </template>
    </PageHeader>

    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!keys" class="h-40 w-full rounded-[22px]" />
    <section v-else-if="!keys.length" class="flex flex-col items-center gap-3 rounded-[22px] border bg-card p-10 text-center">
      <span class="flex size-12 items-center justify-center rounded-2xl bg-secondary text-primary"><KeyRound class="size-6" aria-hidden="true" /></span>
      <h2 class="text-lg font-bold">No SSH keys yet</h2>
      <p class="max-w-md text-sm text-muted-foreground">Add the public key from your computer once, then choose it whenever you create a machine.</p>
      <Button v-if="canManage" class="mt-1" @click="adding = true">Add your first key</Button>
    </section>
    <section v-else class="rounded-[22px] border bg-card p-6">
      <SectionHeader title="Keys" :hint="`${keys.length} ${keys.length === 1 ? 'key' : 'keys'} in ${auth.organization?.name}`">
        <SearchBox v-if="keys.length > 3" v-model="search" label="Search SSH keys" />
      </SectionHeader>
      <p v-if="search && !shown.length" class="mt-4 text-muted-foreground">Nothing matches your search.</p>
      <ul class="mt-4 divide-y">
        <li v-for="key in shown" :key="key.id" class="flex flex-wrap items-center gap-3 py-3">
          <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-secondary text-primary"><KeyRound class="size-5" aria-hidden="true" /></span>
          <div class="min-w-0 flex-1">
            <p class="flex flex-wrap items-center gap-2 font-semibold">{{ key.name }} <span class="text-[13px] font-normal text-muted-foreground">{{ key.type.replace('ssh-', '') }}</span>
              <span class="rounded-full px-2 py-0.5 text-[11px] font-semibold" :class="key.project ? 'bg-secondary text-secondary-foreground' : 'bg-muted text-muted-foreground'">{{ key.project?.name ?? 'All projects' }}</span></p>
            <p class="truncate font-mono text-xs text-muted-foreground">{{ key.fingerprint }}</p>
          </div>
          <span class="text-[13px] text-muted-foreground">Added {{ dateTimeText(key.created_at) }}</span>
          <Button variant="danger-ghost" size="icon-sm" v-if="canManage" :aria-label="`Remove ${key.name}`" @click="removing = key; confirmOpen = true"><Trash2 class="size-4" aria-hidden="true" /></Button>
        </li>
      </ul>
    </section>

    <AddSshKeyDialog v-model:open="adding" :org="org" :project="currentId ?? null" @added="added" />
    <ConfirmDialog
      v-model:open="confirmOpen"
      :title="`Remove ${removing?.name ?? 'key'}?`"
      description="New machines can't use it any more. Machines that already have it keep it until you remove it on the machine."
      confirm="Remove key"
      destructive
      @confirmed="remove"
    />
  </div>
</template>
