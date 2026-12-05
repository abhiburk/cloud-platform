<script setup lang="ts">
import SectionTabs from '@/components/layout/SectionTabs.vue'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { HardDrive, Image as ImageIcon, Network as NetworkIcon, Server } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { toast } from 'vue-sonner'

import SectionHeader from '@/components/layout/SectionHeader.vue'
import ProjectActions from '@/components/projects/ProjectActions.vue'
import ProjectForm from '@/components/projects/ProjectForm.vue'
import ProjectIcon from '@/components/projects/ProjectIcon.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import FormField from '@/components/forms/FormField.vue'
import { Skeleton } from '@/components/ui/skeleton'
import RefreshButton from '@/components/layout/RefreshButton.vue'
import { errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { useSpend } from '@/lib/billing'
import { dateTimeText } from '@/lib/dates'
import { formatMoney } from '@/lib/onboarding'
import {PROJECT_PURPOSES, projectsApi, useProjects } from '@/lib/projects'
import { quotaAmount, quotasApi } from '@/lib/quotas'
import { useAuth } from '@/stores/auth'

/** One project: a header, then tabs — Overview (what it holds, what it costs so far) and Settings (ending with Delete). */
const auth = useAuth()
const route = useRoute()
const router = useRouter()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
const id = computed(() => String(route.params.project))
const { currentId, choose } = useProjects(computed(() => auth.organization?.id))
const { data: project, error } = useQuery({ queryKey: computed(() => ['project', org.value, id.value]), queryFn: () => projectsApi.get(org.value, id.value) })
const { data: spend } = useSpend(computed(() => auth.organization?.id), computed(() => auth.can('billing.view')))
const spent = computed(() => spend.value?.projects.find((p) => p.id === id.value)?.amount)
const top = computed(() => (spend.value?.resources ?? []).filter((r) => r.project_id === id.value).slice(0, 5))

const form = ref({ name: '', description: '', purpose: null as string | null, icon: 'folder', color: 'teal' })
watch(project, (p) => { if (p) form.value = { name: p.name, description: p.description ?? '', purpose: p.purpose, icon: p.icon, color: p.color } }, { immediate: true })
const errors = ref<FieldErrors>({})
const busy = ref(false)
const refresh = async () => {
  await queries.invalidateQueries({ queryKey: ['project', org.value, id.value] })
  await queries.invalidateQueries({ queryKey: ['projects', org.value] })
}
async function save(): Promise<void> {
  busy.value = true
  errors.value = {}
  try {
    await projectsApi.update(org.value, id.value, { ...form.value, name: form.value.name.trim(), description: form.value.description.trim() || null })
    await refresh()
    toast.success('Saved')
  } catch (e) {
    errors.value = fieldErrors(e) ?? {}
    if (!Object.keys(errors.value).length) toast.error(errorMessage(e))
  } finally {
    busy.value = false
  }
}
const imageInput = ref<HTMLInputElement | null>(null)
async function upload(event: Event): Promise<void> {
  const file = (event.target as HTMLInputElement).files?.[0]
  if (!file) return
  try {
    await projectsApi.uploadIcon(org.value, id.value, file)
    await refresh()
  } catch (e) {
    toast.error(fieldErrors(e)?.image ?? errorMessage(e))
  }
}
async function removeImage(): Promise<void> {
  await projectsApi.removeIcon(org.value, id.value)
  await refresh()
}
// Its own caps, per resource (empty: only the organization's limits apply; docs/QUOTAS.md). Owner and admins set them.
const { data: quotas } = useQuery({ queryKey: computed(() => ['project-quotas', org.value, id.value]), queryFn: () => quotasApi.project(org.value, id.value) })
const caps = ref<Record<string, string>>({})
watch(quotas, (q) => { caps.value = Object.fromEntries((q ?? []).map((r) => [r.key, r.project.limit === null ? '' : String(r.project.limit)])) }, { immediate: true })
const limitErrors = ref<FieldErrors>({})
const savingLimits = ref(false)
async function saveLimits(): Promise<void> {
  savingLimits.value = true
  limitErrors.value = {}
  try {
    const limits = (quotas.value ?? []).map((r) => ({ resource: r.key, limit: String(caps.value[r.key] ?? '').trim() === '' ? null : Number(caps.value[r.key]) }))
    queries.setQueryData(['project-quotas', org.value, id.value], await quotasApi.setProject(org.value, id.value, limits))
    toast.success('Limits saved')
  } catch (e) {
    limitErrors.value = fieldErrors(e) ?? {}
    toast.error(Object.keys(limitErrors.value).length ? 'Check the numbers.' : errorMessage(e))
  } finally {
    savingLimits.value = false
  }
}
const capOf = { 'virtual-machines.index': 'compute.machines', 'volumes.index': 'storage.volumes', 'networks.index': 'network.networks' } as const
const capFor = (list: keyof typeof capOf) => quotas.value?.find((r) => r.key === capOf[list])?.project.limit ?? null
const moreOpen = ref(false)
// Tabs under the header, each with its own address (/projects/:project/:tab): what it holds and costs, its own limits, its settings.
const tab = computed(() => (route.params.tab === 'settings' || route.params.tab === 'limits' ? route.params.tab : 'overview'))
// The resource lists show the current project: open one here, working in this project.
async function open(list: 'virtual-machines.index' | 'volumes.index' | 'networks.index'): Promise<void> {
  if (currentId.value !== id.value) await choose(id.value)
  await router.push({ name: list })
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!project" class="h-64 rounded-[22px]" />
    <template v-else>
      <!-- Same layout as DetailHeader: on phones the name keeps the width and "Created" moves below. -->
      <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-5 sm:flex-row sm:items-center sm:p-6">
        <div class="flex min-w-0 flex-1 items-start gap-3 sm:items-center sm:gap-4">
        <ProjectIcon :icon="project.icon" :color="project.color" :image="project.icon_url" size="lg" class="shrink-0" />
        <div class="min-w-0 flex-1">
          <div class="flex flex-wrap items-center gap-2">
            <h1 class="min-w-0 text-xl font-bold [overflow-wrap:anywhere] sm:text-2xl">{{ project.name }}</h1>
            <span v-if="project.purpose" class="rounded-full bg-secondary px-2.5 py-0.5 text-[12px] font-semibold text-secondary-foreground">{{ PROJECT_PURPOSES[project.purpose]?.label }}</span>
            <span v-if="project.is_default" class="rounded-full bg-muted px-2.5 py-0.5 text-[12px] font-semibold text-muted-foreground">Default</span>
            <span v-if="currentId === project.id" class="rounded-full bg-success px-2.5 py-0.5 text-[12px] font-semibold text-success-foreground" title="The project you work in: lists and new resources follow it">✓ Current</span>
          </div>
          <p class="mt-1 text-sm break-words text-muted-foreground" :class="moreOpen ? '' : 'line-clamp-2'">{{ project.description ?? 'No description.' }}</p>
          <button v-if="(project.description?.length ?? 0) > 160" type="button" class="mt-0.5 text-[13px] font-semibold text-primary hover:underline" :aria-expanded="moreOpen" @click="moreOpen = !moreOpen">{{ moreOpen ? 'Show less' : 'Show more' }}</button>
        </div>
        </div>
        <div class="flex items-center gap-4 text-sm sm:border-l sm:pl-5">
          <div class="mr-auto sm:text-right">
            <p class="text-[12px] text-muted-foreground uppercase">Created</p>
            <p class="font-medium">{{ dateTimeText(project.created_at) }}</p>
          </div>
          <RefreshButton />
        </div>
      </section>

      <SectionTabs :model-value="tab" label="Project sections"
        :options="([['overview', 'Overview'], ['limits', 'Limits'], ['settings', 'Settings']] as const).map((t) => ({ value: t[0], label: t[1], to: { name: 'projects.show', params: { project: project!.id, tab: t[0] === 'overview' ? undefined : t[0] } } }))" />

      <template v-if="tab === 'overview'">

      <div class="grid gap-4 md:grid-cols-3">
        <button v-for="r in ([['virtual-machines.index', 'Machines', project.resources.machines, Server], ['volumes.index', 'Volumes', project.resources.volumes, HardDrive], ['networks.index', 'Networks', project.resources.networks, NetworkIcon]] as const)"
          :key="r[0]" type="button" class="flex items-center gap-4 rounded-[22px] border bg-card p-5 text-left hover:border-primary/40" @click="open(r[0])">
          <span class="flex size-11 items-center justify-center rounded-xl bg-secondary text-primary"><component :is="r[3]" class="size-5" aria-hidden="true" /></span>
          <span><span class="block text-[13px] text-muted-foreground">{{ r[1] }}</span><span class="font-mono text-2xl font-bold">{{ r[2] }}</span>
            <span v-if="capFor(r[0]) !== null" class="ml-1 text-[13px] text-muted-foreground">of {{ capFor(r[0]) }}</span></span>
        </button>
      </div>

      <section v-if="spend" class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
        <SectionHeader title="Spend since your last invoice" hint="Before tax, updated hourly. On your organization's one invoice." />
        <p class="font-mono text-3xl font-bold">{{ formatMoney(spent?.amount ?? '0.00', spent?.currency ?? spend.currency) }}</p>
        <ul v-if="top.length" class="divide-y text-sm">
          <li v-for="r in top" :key="`${r.kind}:${r.id}`" class="flex gap-3 py-2"><span class="w-20 text-[12px] text-muted-foreground capitalize">{{ r.kind }}</span>
            <span class="flex-1 truncate font-mono">{{ r.name ?? r.id }}</span><span class="font-mono">{{ formatMoney(r.amount.amount, r.amount.currency) }}</span></li>
        </ul>
      </section>

      </template>

      <template v-else-if="tab === 'settings'">
      <Alert v-if="!auth.can('resources.manage')"><AlertDescription>Your role can see this project but not change it.</AlertDescription></Alert>
      <form v-else class="flex flex-col gap-5 rounded-[22px] border bg-card p-6" @submit.prevent="save">
        <SectionHeader title="Settings" hint="Name, description and how it looks in the project menu." />
        <ProjectForm v-model="form" :errors="errors" :image="project.icon_url" />
        <div class="flex flex-wrap items-center gap-2">
          <Button type="button" variant="outline" size="sm" @click="imageInput?.click()"><ImageIcon class="size-4" aria-hidden="true" />{{ project.icon_url ? 'Change image' : 'Upload an image instead' }}</Button>
          <Button v-if="project.icon_url" type="button" variant="danger-ghost" size="sm" @click="removeImage">Remove image</Button>
          <input ref="imageInput" type="file" accept="image/jpeg,image/png,image/webp" class="hidden" aria-label="Project image" @change="upload" />
        </div>
        <div class="flex flex-wrap gap-3">
          <Button type="submit" :disabled="busy || !form.name.trim()">{{ busy ? 'Saving…' : 'Save' }}</Button>
        </div>
      </form>


      <section v-if="auth.can('organization.update')" class="flex flex-wrap items-center gap-4 rounded-[22px] border border-destructive/30 bg-card p-6">
        <div class="min-w-64 flex-1">
          <h2 class="text-[17px] font-bold">Delete project</h2>
          <p class="mt-0.5 text-[13px] text-muted-foreground">Only an empty project can be deleted, and never the default one. Its resources are never deleted with it.</p>
        </div>
        <ProjectActions :project="project" variant="button" />
      </section>
      </template>

      <template v-else>
      <form class="flex flex-col gap-5 rounded-[22px] border bg-card p-6" @submit.prevent="saveLimits">
        <SectionHeader title="Limits" hint="Caps for this project alone; leave empty for none. Your organization's limits always apply too." />
        <Alert v-if="!auth.can('organization.update')"><AlertDescription>Only the owner and admins can change this project's limits.</AlertDescription></Alert>
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
          <FormField v-for="(r, i) in quotas ?? []" :id="`limit-${r.key}`" :key="r.key" :label="r.unit === 'gb' ? `${r.label} (GB)` : r.label" :error="limitErrors[`limits.${i}.limit`]"
            :hint="`${quotaAmount(r.project.used, r.unit)} in use here${r.limit === null ? '' : ` · organization: ${quotaAmount(r.limit, r.unit)}`}`">
            <Input :id="`limit-${r.key}`" v-model="caps[r.key]" type="number" min="0" inputmode="numeric" placeholder="No limit" class="h-10" :disabled="!auth.can('organization.update')" :aria-invalid="!!limitErrors[`limits.${i}.limit`]" />
          </FormField>
        </div>
        <div v-if="auth.can('organization.update')"><Button type="submit" :disabled="savingLimits">{{ savingLimits ? 'Saving…' : 'Save limits' }}</Button></div>
      </form>
      </template>
    </template>
  </div>
</template>
