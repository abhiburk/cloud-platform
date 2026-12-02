<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { BookOpen, Copy, KeyRound, Plus, TriangleAlert } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { agoText, dateText } from '@/lib/dates'
import { accessIn, tokensApi, type ApiToken, type TokenAbility } from '@/lib/developers'
import { useAuth } from '@/stores/auth'

/**
 * Developers: API tokens for the organization you're in (the same API the portal uses, with a Bearer token), and how to
 * call it. A token is shown once; it never does more than your role, and only resources and billing.
 */
const auth = useAuth()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
const { data: tokens } = useQuery({ queryKey: computed(() => ['api-tokens', org.value]), queryFn: () => tokensApi.list(org.value) })
const refresh = () => queries.invalidateQueries({ queryKey: ['api-tokens', org.value] })
const origin = window.location.origin
const example = computed(() => `curl -H "Authorization: Bearer $TOKEN" \\\n  ${origin}/api/v1/organizations/${org.value}/virtual-machines`)
async function copy(text: string): Promise<void> {
  await navigator.clipboard.writeText(text)
  toast.success('Copied')
}

// New token: a name, access per area (none, read, read and write; only what your role has), and an expiry.
type Level = 'none' | 'read' | 'write'
const areas = computed(() => [
  { key: 'resources' as const, label: 'Resources', hint: 'Machines, volumes, networks, projects', read: auth.can('resources.view'), write: auth.can('resources.manage') },
  { key: 'billing' as const, label: 'Billing', hint: 'Invoices, payments, wallet, billing profile', read: auth.can('billing.view'), write: auth.can('billing.manage') },
])
const open = ref(false)
const form = ref({ name: '', resources: 'read' as Level, billing: 'none' as Level, expires: '90' })
const errors = ref<FieldErrors>({})
const busy = ref(false)
const created = ref<string | null>(null)
function start(): void {
  form.value = { name: '', resources: auth.can('resources.view') ? 'read' : 'none', billing: 'none', expires: '90' }
  errors.value = {}
  created.value = null
  open.value = true
}
const abilities = computed(() => (['resources', 'billing'] as const).flatMap((a) => (form.value[a] === 'none' ? [] : [`${a}:${form.value[a]}` as TokenAbility])))
async function create(): Promise<void> {
  busy.value = true
  errors.value = {}
  try {
    const made = await tokensApi.create(org.value, { name: form.value.name.trim(), abilities: abilities.value, expires_in_days: form.value.expires === 'never' ? null : Number(form.value.expires) })
    created.value = made.plain_text_token
    await refresh()
  } catch (e) {
    errors.value = fieldErrors(e) ?? {}
    if (!Object.keys(errors.value).length) toast.error(errorMessage(e))
  } finally {
    busy.value = false
  }
}

const revoking = ref<ApiToken | null>(null)
const revokeOpen = ref(false)
function askRevoke(t: ApiToken): void { revoking.value = t; revokeOpen.value = true }
async function revoke(): Promise<void> {
  const t = revoking.value
  if (!t) return
  try {
    await tokensApi.revoke(org.value, t.id)
    await refresh()
    toast.success(`Revoked ${t.name}`)
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
const expired = (t: ApiToken) => !!t.expires_at && new Date(t.expires_at) < new Date()
</script>

<template>
  <div class="flex flex-col gap-5">
    <PageHeader title="Developers" :description="`Use the API with a token: the same API the portal uses, for ${auth.organization?.name}.`">
      <template #actions>
        <Button as-child variant="outline" class="h-10 px-3 sm:h-11 sm:px-5"><a href="/docs/api" target="_blank" rel="noopener"><BookOpen class="size-4" aria-hidden="true" /><span class="hidden sm:inline">API reference</span><span class="sm:hidden">Docs</span></a></Button>
        <Button class="h-10 px-3 sm:h-11 sm:px-5" @click="start"><Plus class="size-4" aria-hidden="true" /><span class="hidden sm:inline">New token</span><span class="sm:hidden">New</span></Button>
      </template>
    </PageHeader>

    <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
      <SectionHeader title="API tokens" :hint="auth.can('members.manage') ? 'Everyone\'s tokens for this organization. Each works only here, never beyond its owner\'s role.' : 'Your tokens for this organization. Each works only here, never beyond your role.'" />
      <Skeleton v-if="!tokens" class="h-24 rounded-2xl" />
      <p v-else-if="!tokens.length" class="text-sm text-muted-foreground">No tokens yet. Make one to call the API from a script, CI or Terraform.</p>
      <ul v-else class="divide-y">
        <li v-for="t in tokens" :key="t.id" class="flex flex-wrap items-center gap-x-4 gap-y-2 py-3">
          <span class="flex size-9 shrink-0 items-center justify-center rounded-xl bg-secondary text-primary"><KeyRound class="size-4" aria-hidden="true" /></span>
          <div class="min-w-0 flex-[1_1_220px]">
            <p class="flex flex-wrap items-center gap-2 font-semibold">{{ t.name }}<span v-if="!t.mine" class="text-[12px] font-normal text-muted-foreground">· {{ t.owner.name }}</span>
              <span v-if="expired(t)" class="rounded-full bg-destructive/10 px-2 py-0.5 text-[11px] font-semibold text-destructive">Expired</span></p>
            <p class="flex flex-wrap gap-x-3 text-[13px] text-muted-foreground">
              <span v-for="a in (['resources', 'billing'] as const).filter((x) => accessIn(t.abilities, x))" :key="a"><span class="capitalize">{{ a }}</span>: {{ accessIn(t.abilities, a)?.toLowerCase() }}</span>
            </p>
          </div>
          <div class="text-[13px] text-muted-foreground">
            <p>Last used {{ t.last_used_at ? agoText(t.last_used_at) : 'never' }}</p>
            <p>{{ t.expires_at ? (expired(t) ? 'Expired' : 'Expires') + ' ' + dateText(t.expires_at) : 'Never expires' }}</p>
          </div>
          <Button variant="outline" size="sm" class="text-destructive hover:text-destructive" @click="askRevoke(t)">Revoke</Button>
        </li>
      </ul>
    </section>

    <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
      <SectionHeader title="Use the API" hint="Send the token as a Bearer token. Every endpoint is in the API reference." />
      <dl class="grid gap-3 text-sm sm:grid-cols-2">
        <div><dt class="text-[12px] text-muted-foreground">Base URL</dt><dd class="flex items-center gap-2"><code class="min-w-0 font-mono font-medium break-all">{{ origin }}/api/v1</code>
          <button type="button" class="text-muted-foreground hover:text-foreground" aria-label="Copy base URL" @click="copy(`${origin}/api/v1`)"><Copy class="size-3.5" aria-hidden="true" /></button></dd></div>
        <div><dt class="text-[12px] text-muted-foreground">Organization ID</dt><dd class="flex items-center gap-2"><code class="min-w-0 font-mono font-medium break-all">{{ org }}</code>
          <button type="button" class="text-muted-foreground hover:text-foreground" aria-label="Copy organization ID" @click="copy(org)"><Copy class="size-3.5" aria-hidden="true" /></button></dd></div>
      </dl>
      <div class="relative rounded-xl bg-muted p-4">
        <pre class="overflow-x-auto pr-8 font-mono text-[13px] leading-6">{{ example }}</pre>
        <button type="button" class="absolute top-3 right-3 text-muted-foreground hover:text-foreground" aria-label="Copy example" @click="copy(example.replace('\\\n  ', ''))"><Copy class="size-4" aria-hidden="true" /></button>
      </div>
      <p class="text-[12px] text-muted-foreground">Tokens reach this organization's resources and billing only: not the team, its settings or other tokens. Up to 120 requests a minute per token.</p>
    </section>

    <Dialog v-model:open="open">
      <DialogContent class="sm:max-w-lg">
        <template v-if="!created">
          <DialogHeader>
            <DialogTitle>New API token</DialogTitle>
            <DialogDescription>For {{ auth.organization?.name }} only. Give it the least access the job needs.</DialogDescription>
          </DialogHeader>
          <form class="flex flex-col gap-4" novalidate @submit.prevent="create">
            <FormField id="token-name" label="Name" :error="errors.name" hint="What it's for, e.g. GitHub Actions deploys."><Input id="token-name" v-model="form.name" class="h-10" maxlength="80" /></FormField>
            <div v-for="a in areas" :key="a.key" class="flex flex-col gap-1.5">
              <p class="text-sm font-semibold">{{ a.label }} <span class="font-normal text-muted-foreground">· {{ a.hint }}</span></p>
              <div role="radiogroup" :aria-label="`${a.label} access`" class="grid grid-cols-3 gap-1 rounded-xl bg-muted p-1">
                <button v-for="l in (['none', 'read', 'write'] as const)" :key="l" type="button" role="radio" :aria-checked="form[a.key] === l"
                  :disabled="(l === 'read' && !a.read) || (l === 'write' && !a.write)" class="h-9 rounded-lg text-[13px] font-semibold disabled:opacity-40"
                  :class="form[a.key] === l ? 'bg-card text-foreground shadow-sm' : 'text-muted-foreground hover:text-foreground'" @click="form[a.key] = l">{{ l === 'none' ? 'No access' : l === 'read' ? 'Read' : 'Read and write' }}</button>
              </div>
            </div>
            <p v-if="errors.abilities" class="text-sm text-destructive">{{ errors.abilities }}</p>
            <FormField id="token-expiry" label="Expires">
              <Select v-model="form.expires">
                <SelectTrigger id="token-expiry" class="h-10 w-full"><SelectValue /></SelectTrigger>
                <SelectContent><SelectItem v-for="d in ['7', '30', '90', '365']" :key="d" :value="d">In {{ d === '365' ? 'a year' : `${d} days` }}</SelectItem><SelectItem value="never">Never</SelectItem></SelectContent>
              </Select>
            </FormField>
            <DialogFooter>
              <Button type="button" variant="outline" @click="open = false">Cancel</Button>
              <Button type="submit" :disabled="busy || !form.name.trim() || !abilities.length">{{ busy ? 'Making…' : 'Make token' }}</Button>
            </DialogFooter>
          </form>
        </template>
        <template v-else>
          <DialogHeader>
            <DialogTitle>Copy your token now</DialogTitle>
            <DialogDescription>It is shown this once. We keep only a fingerprint of it, so it can't be shown again: if you lose it, revoke it and make another.</DialogDescription>
          </DialogHeader>
          <div class="flex items-center gap-2 rounded-xl border bg-muted p-3">
            <code class="min-w-0 flex-1 font-mono text-[13px] break-all">{{ created }}</code>
            <Button variant="outline" size="sm" @click="copy(created)"><Copy class="size-4" aria-hidden="true" />Copy</Button>
          </div>
          <p class="flex items-start gap-2 text-[13px] text-muted-foreground"><TriangleAlert class="mt-0.5 size-4 shrink-0 text-warning-foreground" aria-hidden="true" />Keep it like a password: anyone with it can act in {{ auth.organization?.name }} with the access you chose.</p>
          <DialogFooter><Button @click="open = false">I've saved it</Button></DialogFooter>
        </template>
      </DialogContent>
    </Dialog>
    <ConfirmDialog v-model:open="revokeOpen" :title="`Revoke ${revoking?.name}?`" description="Anything using it stops working at once. This can't be undone." confirm="Revoke token" destructive @confirmed="revoke" />
  </div>
</template>
