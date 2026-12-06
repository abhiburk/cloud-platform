<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Archive } from 'lucide-vue-next'
import { computed, nextTick, ref, watch } from 'vue'
import { useRouter } from 'vue-router'

import NotReadyAlert from '@/components/billing/NotReadyAlert.vue'
import CountryFlag from '@/components/catalog/CountryFlag.vue'
import FormField from '@/components/forms/FormField.vue'
import NoticeBox from '@/components/layout/NoticeBox.vue'
import NotOffered from '@/components/layout/NotOffered.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import TargetProject from '@/components/projects/TargetProject.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/skeleton'
import { Switch } from '@/components/ui/switch'
import { errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { useAccountStatus } from '@/lib/billing'
import { bucketsApi } from '@/lib/objectStorage'
import { formatMoney, onboardingApi, scrollToTop } from '@/lib/onboarding'
import { useProjects } from '@/lib/projects'
import { startTask } from '@/lib/tasks'
import { useAuth } from '@/stores/auth'

/** Create a bucket (docs/OBJECT_STORAGE.md): region, name, quota, access, versioning; billed per GB stored. */
const auth = useAuth()
const router = useRouter()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
const { data: options } = useQuery({ queryKey: computed(() => ['bucket-options', org.value]), queryFn: () => bucketsApi.options(org.value) })
const { data: onboarding } = useQuery({ queryKey: computed(() => ['onboarding', org.value]), queryFn: () => onboardingApi.state(org.value) })
const ready = computed(() => onboarding.value?.ready_for_service === true)
const { blocked } = useAccountStatus()
const { target } = useProjects(org)
const form = ref({ region: '', name: '', quota: undefined as number | undefined, policy: 'private' as 'private' | 'public', versioning: false })
watch(options, (o) => { form.value.region ||= o?.regions[0]?.id ?? '' }, { immediate: true })
const errors = ref<FieldErrors>({})
const failure = ref('')
const busy = ref(false)
async function create(): Promise<void> {
  busy.value = true
  errors.value = {}
  failure.value = ''
  try {
    const f = form.value
    await bucketsApi.create(org.value, { name: f.name.trim(), region_id: f.region, quota_gb: f.quota || null, policy: f.policy, versioning: f.versioning, project_id: target.value?.id ?? null })
    queries.invalidateQueries({ queryKey: ['buckets', org.value] })
    startTask(`Creating bucket ${f.name.trim()}`)
    await router.push({ name: 'buckets.index' })
  } catch (e) {
    errors.value = fieldErrors(e) ?? {}
    failure.value = Object.keys(errors.value).length ? '' : errorMessage(e)
    await nextTick()
    scrollToTop()
  } finally {
    busy.value = false
  }
}
const choice = (on: boolean) => (on ? 'border-primary bg-accent ring-1 ring-primary' : 'bg-card hover:bg-muted')
</script>

<template>
  <div class="flex flex-col gap-6">
    <div>
      <h1 class="text-[26px] font-bold tracking-tight">Create a bucket</h1>
      <p class="mt-1 text-muted-foreground">S3-compatible object storage in one region. Billed for what it holds, per GB an hour; an empty bucket costs nothing.</p>
    </div>
    <NotReadyAlert v-if="onboarding && !ready" :state="onboarding" what="buckets" />
    <Alert v-if="failure" variant="destructive"><AlertDescription>{{ failure }}</AlertDescription></Alert>
    <Alert v-if="Object.keys(errors).length" variant="destructive"><AlertDescription><ul class="list-disc pl-5"><li v-for="(message, field) in errors" :key="field">{{ message }}</li></ul></AlertDescription></Alert>

    <div v-if="!options" class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_340px]"><Skeleton class="h-80 rounded-[22px]" /><Skeleton class="h-60 rounded-[22px]" /></div>
    <NotOffered v-else-if="!options.regions.length" :icon="Archive" title="Object storage isn't available yet" description="Buckets aren't offered right now."
      :ask="{ category: 'storage', subject: 'Please enable object storage for us' }" />
    <div v-else class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_340px]">
      <div class="flex flex-col gap-5">
        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Region" hint="Where its data is kept." />
          <div role="radiogroup" aria-label="Region" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <button v-for="r in options.regions" :key="r.id" type="button" role="radio" :aria-checked="form.region === r.id" class="rounded-2xl border p-4 text-left" :class="choice(form.region === r.id)" @click="form.region = r.id">
              <span class="flex items-center gap-2 font-semibold"><CountryFlag :code="r.country_code" size="sm" />{{ r.name }}</span>
            </button>
          </div>
        </section>
        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Bucket" />
          <FormField id="bucket-name" label="Name" :error="errors.name" hint="3 to 63 lowercase letters, digits and hyphens. Names are shared across the object store: choose a distinctive one.">
            <Input id="bucket-name" v-model="form.name" class="h-10 max-w-md font-mono" placeholder="acme-media" autocomplete="off" spellcheck="false" :aria-invalid="!!errors.name" />
          </FormField>
          <FormField id="bucket-quota" label="Quota (GB)" optional :error="errors.quota_gb" hint="The most it may hold; leave empty for no limit. You can change it later.">
            <Input id="bucket-quota" v-model.number="form.quota" type="number" min="1" class="h-10 max-w-40" />
          </FormField>
          <div class="flex flex-col gap-2">
            <span class="text-sm font-medium">Access</span>
            <div role="radiogroup" aria-label="Access" class="grid gap-3 sm:grid-cols-2">
              <button type="button" role="radio" :aria-checked="form.policy === 'private'" class="rounded-2xl border p-4 text-left" :class="choice(form.policy === 'private')" @click="form.policy = 'private'">
                <span class="block font-semibold">Private</span><span class="text-[13px] text-muted-foreground">Only with your keys.</span></button>
              <button type="button" role="radio" :aria-checked="form.policy === 'public'" class="rounded-2xl border p-4 text-left" :class="choice(form.policy === 'public')" @click="form.policy = 'public'">
                <span class="block font-semibold">Public read</span><span class="text-[13px] text-muted-foreground">Anyone with a link can download its objects.</span></button>
            </div>
            <NoticeBox v-if="form.policy === 'public'">Anyone who knows an object's address can download it. Keep private data in a private bucket.</NoticeBox>
          </div>
          <label class="flex items-start justify-between gap-4 rounded-2xl border p-4">
            <span><span class="block font-semibold">Versioning</span><span class="text-[13px] text-muted-foreground">Keep earlier versions of objects when they are overwritten or deleted. Earlier versions count toward what's stored.</span></span>
            <Switch v-model="form.versioning" aria-label="Versioning" />
          </label>
        </section>
      </div>
      <aside class="flex flex-col gap-4 rounded-[22px] border bg-card p-6 lg:sticky lg:top-6" aria-label="Summary">
        <h2 class="text-[17px] font-bold">Summary</h2>
        <dl class="flex flex-col gap-2.5 text-sm">
          <TargetProject />
          <div class="flex gap-3"><dt class="text-muted-foreground">Region</dt><dd class="ml-auto">{{ options.regions.find((r) => r.id === form.region)?.name ?? '—' }}</dd></div>
          <div class="flex gap-3"><dt class="text-muted-foreground">Quota</dt><dd class="ml-auto font-mono">{{ form.quota ? `${form.quota} GB` : 'none' }}</dd></div>
          <div class="flex gap-3"><dt class="text-muted-foreground">Access</dt><dd class="ml-auto">{{ form.policy === 'public' ? 'Public read' : 'Private' }}</dd></div>
        </dl>
        <div class="rounded-2xl bg-muted p-4">
          <p class="text-[13px] text-muted-foreground">Per GB stored</p>
          <p class="font-mono text-2xl font-bold">{{ options.price ? `${formatMoney(options.price.per_gb_hour.amount, options.price.per_gb_hour.currency)}/h` : 'Free' }}</p>
          <p v-if="options.price?.per_gb_month" class="font-mono text-[13px] text-muted-foreground">about {{ formatMoney(options.price.per_gb_month.amount, options.price.per_gb_month.currency) }} a month</p>
        </div>
        <p class="text-[13px] text-muted-foreground">Plus tax. Billed each hour for what it holds; an empty bucket costs nothing.</p>
        <Button class="h-11" :disabled="busy || !ready || blocked || !form.name.trim() || !form.region" @click="create">{{ busy ? 'Creating…' : 'Create bucket' }}</Button>
      </aside>
    </div>
  </div>
</template>
