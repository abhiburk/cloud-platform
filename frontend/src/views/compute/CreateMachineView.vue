<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Check, Plus } from 'lucide-vue-next'
import { computed, nextTick, ref, watch } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import { toast } from 'vue-sonner'

import AddSshKeyDialog from '@/components/compute/AddSshKeyDialog.vue'
import FormField from '@/components/forms/FormField.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { Switch } from '@/components/ui/switch'
import { errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { computeApi, memory, type SshKey } from '@/lib/compute'
import { formatMoney, onboardingApi, scrollToTop } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/**
 * Create a machine (design: Workspace — Create machine). Every price is CloudBill's quote for this organization; the
 * month total is CloudBill's own sum (POST …/machines/estimate), never added up here. Creating needs a ready account.
 */
const auth = useAuth()
const router = useRouter()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)

const { data: catalog, error: catalogError } = useQuery({ queryKey: computed(() => ['catalog', org.value]), queryFn: () => computeApi.catalog(org.value), staleTime: 5 * 60 * 1000 })
const { data: keys } = useQuery({ queryKey: computed(() => ['ssh-keys', org.value]), queryFn: () => computeApi.sshKeys(org.value) })
const { data: onboarding } = useQuery({ queryKey: computed(() => ['onboarding', org.value]), queryFn: () => onboardingApi.state(org.value) })
const ready = computed(() => onboarding.value?.ready_for_service === true)

const form = ref({ region: '', image: '', size: '', key: '', ipv4: true, name: '' })
const imagesHere = computed(() => (catalog.value?.images ?? []).filter((i) => i.regions.some((r) => r.region_id === form.value.region)))
const region = computed(() => catalog.value?.regions.find((r) => r.id === form.value.region))
const image = computed(() => imagesHere.value.find((i) => i.name === form.value.image))
const size = computed(() => catalog.value?.sizes.find((s) => s.id === form.value.size))
const ipv4 = computed(() => catalog.value?.extras.find((e) => e.code === 'public_ipv4'))

// Sensible first choices, kept valid as the catalog and the region change.
watch(catalog, (c) => {
  if (!c) return
  form.value.region ||= c.regions[0]?.id ?? ''
  form.value.size ||= c.sizes[0]?.id ?? ''
  if (!ipv4.value) form.value.ipv4 = false
}, { immediate: true })
watch(imagesHere, (list) => {
  if (!list.some((i) => i.name === form.value.image)) form.value.image = list[0]?.name ?? ''
}, { immediate: true })
watch(keys, (k) => { if (k && !k.some((x) => x.id === form.value.key)) form.value.key = k[0]?.id ?? '' }, { immediate: true })
watch([image, size], ([i, s]) => {
  if (!form.value.name && i && s) form.value.name = `${i.name.split(' ')[0]!.toLowerCase()}-${s.code}-01`
}, { immediate: true })

const { data: estimate, isFetching: estimating } = useQuery({
  queryKey: computed(() => ['machine-estimate', org.value, form.value.size, form.value.ipv4]),
  queryFn: () => computeApi.estimate(org.value, form.value.size, form.value.ipv4),
  enabled: computed(() => !!form.value.size),
  staleTime: 5 * 60 * 1000,
})

const errors = ref<FieldErrors>({})
const failure = ref('')
const busy = ref(false)
const adding = ref(false)
function keyAdded(key: SshKey): void {
  queries.setQueryData(['ssh-keys', org.value], [...(keys.value ?? []), key])
  form.value.key = key.id
}

async function create(): Promise<void> {
  busy.value = true
  errors.value = {}
  failure.value = ''
  try {
    const regionImage = image.value?.regions.find((r) => r.region_id === form.value.region)?.image_id
    const machine = await computeApi.create(org.value, {
      name: form.value.name.trim(), region_id: form.value.region, image_id: regionImage, size_id: form.value.size,
      ssh_key_id: form.value.key || null, public_ipv4: form.value.ipv4,
    })
    queries.invalidateQueries({ queryKey: ['machines', org.value] })
    toast.success(`Creating ${machine.name}`, { description: 'It will be ready in about a minute.' })
    await router.push({ name: 'machine', params: { id: machine.id } })
  } catch (error) {
    errors.value = fieldErrors(error) ?? {}
    failure.value = Object.keys(errors.value).length ? '' : errorMessage(error)
    await nextTick()
    scrollToTop()
  } finally {
    busy.value = false
  }
}
const choice = (on: boolean) => on ? 'border-primary bg-accent ring-1 ring-primary' : 'bg-card hover:bg-muted'
</script>

<template>
  <div class="flex flex-col gap-6">
    <div>
      <h1 class="text-[26px] font-bold tracking-tight">Create a machine</h1>
      <p class="mt-1 text-muted-foreground">Four quick choices. The price on the right updates as you go.</p>
    </div>

    <Alert v-if="onboarding && !ready">
      <AlertDescription>
        Finish setting up billing before creating machines.
        <RouterLink :to="{ name: 'onboarding' }" class="font-semibold text-primary hover:underline">Continue setup</RouterLink>
      </AlertDescription>
    </Alert>
    <Alert v-if="catalogError" variant="destructive"><AlertDescription>{{ errorMessage(catalogError) }}</AlertDescription></Alert>
    <Alert v-if="failure" variant="destructive"><AlertDescription>{{ failure }}</AlertDescription></Alert>
    <Alert v-if="Object.keys(errors).length" variant="destructive">
      <AlertDescription><ul class="list-disc pl-5"><li v-for="(message, field) in errors" :key="field">{{ message }}</li></ul></AlertDescription>
    </Alert>

    <div v-if="!catalog" class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_340px]"><Skeleton class="h-[600px] rounded-[22px]" /><Skeleton class="h-80 rounded-[22px]" /></div>
    <Alert v-else-if="!catalog.regions.length || !catalog.sizes.length"><AlertDescription>No machines are offered yet. Please check back soon.</AlertDescription></Alert>

    <div v-else class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_340px]">
      <div class="flex flex-col gap-5">
        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Region" hint="Where your machine runs. Pick the one closest to your users.">
            <span v-if="region" class="rounded-full bg-secondary px-3 py-1.5 text-[13px] font-semibold text-secondary-foreground">✓ {{ region.name }}</span>
          </SectionHeader>
          <div role="radiogroup" aria-label="Region" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <button v-for="r in catalog.regions" :key="r.id" type="button" role="radio" :aria-checked="form.region === r.id" class="rounded-2xl border p-4 text-left" :class="choice(form.region === r.id)" @click="form.region = r.id">
              <span class="block font-semibold">{{ r.name }}</span>
              <span class="block text-[13px] text-muted-foreground">{{ r.location ?? r.code }}</span>
            </button>
          </div>
        </section>

        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Image" hint="The operating system installed on first boot.">
            <span v-if="image" class="rounded-full bg-secondary px-3 py-1.5 text-[13px] font-semibold text-secondary-foreground">✓ {{ image.name }}</span>
          </SectionHeader>
          <p v-if="!imagesHere.length" class="text-sm text-muted-foreground">No images are offered in this region yet.</p>
          <div role="radiogroup" aria-label="Image" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <button v-for="i in imagesHere" :key="i.name" type="button" role="radio" :aria-checked="form.image === i.name" class="flex items-center gap-3 rounded-2xl border p-4 text-left" :class="choice(form.image === i.name)" @click="form.image = i.name">
              <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-secondary font-mono text-sm font-bold text-primary">{{ i.name.slice(0, 2) }}</span>
              <span><span class="block font-semibold">{{ i.name }}</span><span class="block text-[13px] text-muted-foreground capitalize">{{ i.os_family }}</span></span>
            </button>
          </div>
        </section>

        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Size" hint="CPU, memory and boot disk.">
            <span v-if="size" class="rounded-full bg-secondary px-3 py-1.5 text-[13px] font-semibold text-secondary-foreground">✓ {{ size.name }}</span>
          </SectionHeader>
          <div role="radiogroup" aria-label="Size" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <button
              v-for="s in catalog.sizes"
              :key="s.id"
              type="button"
              role="radio"
              :aria-checked="form.size === s.id"
              :disabled="!!image && image.min_disk_gb > s.disk_gb"
              class="flex flex-col gap-2 rounded-2xl border p-4 text-left disabled:cursor-not-allowed disabled:opacity-50"
              :class="choice(form.size === s.id)"
              @click="form.size = s.id"
            >
              <span class="font-semibold">{{ s.name }}</span>
              <span class="flex gap-3 font-mono text-[13px] text-muted-foreground"><span>{{ s.cpu }} vCPU</span><span>{{ memory(s.memory_mb) }}</span><span>{{ s.disk_gb }} GB SSD</span></span>
              <span class="mt-1"><span class="font-mono text-lg font-bold">{{ formatMoney(s.price.amount.amount, s.price.amount.currency) }}</span><span class="text-sm text-muted-foreground">/{{ s.price.unit === 'hour' ? 'h' : s.price.unit }}</span></span>
              <span v-if="s.price.monthly && s.price.unit === 'hour'" class="text-[13px] text-muted-foreground">≈ {{ formatMoney(s.price.monthly.amount, s.price.monthly.currency) }}/mo</span>
            </button>
          </div>
        </section>

        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Network and access" hint="A public address and how you sign in." />
          <label v-if="ipv4" class="flex items-center gap-4 rounded-2xl border p-4">
            <span class="flex-1">
              <span class="block font-semibold">{{ ipv4.name }}</span>
              <span class="block text-[13px] text-muted-foreground">{{ formatMoney(ipv4.price.amount.amount, ipv4.price.amount.currency) }} a {{ ipv4.price.unit }} · {{ ipv4.description }} Without one, the machine is reachable only on the private network.</span>
            </span>
            <Switch v-model="form.ipv4" aria-label="Public IPv4 address" />
          </label>
          <FormField id="ssh-key" label="SSH key" :error="errors.ssh_key_id" hint="You sign in as root with this key. No password is set.">
            <div class="flex flex-wrap gap-2">
              <Select v-model="form.key">
                <SelectTrigger id="ssh-key" class="h-10 min-w-64 flex-1" :aria-invalid="!!errors.ssh_key_id"><SelectValue placeholder="Add a key first" /></SelectTrigger>
                <SelectContent><SelectItem v-for="k in keys ?? []" :key="k.id" :value="k.id">{{ k.name }} ({{ k.type.replace('ssh-', '') }})</SelectItem></SelectContent>
              </Select>
              <Button type="button" variant="outline" class="h-10" @click="adding = true"><Plus class="size-4" aria-hidden="true" />Add a new key</Button>
            </div>
          </FormField>
        </section>

        <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Name" hint="Also the machine's hostname." />
          <FormField id="machine-name" label="Name" :error="errors.name" hint="Lowercase letters, numbers and hyphens, like web-prod-01.">
            <Input id="machine-name" v-model="form.name" class="h-10 max-w-md font-mono" autocomplete="off" spellcheck="false" :aria-invalid="!!errors.name" />
          </FormField>
        </section>
      </div>

      <aside class="flex flex-col gap-4 rounded-[22px] border bg-card p-6 lg:sticky lg:top-6" aria-label="Summary">
        <h2 class="text-[17px] font-bold">Summary</h2>
        <dl class="flex flex-col gap-2.5 text-sm">
          <div class="flex gap-3"><dt class="text-muted-foreground">Region</dt><dd class="ml-auto text-right">{{ region?.name ?? '—' }}</dd></div>
          <div class="flex gap-3"><dt class="text-muted-foreground">Image</dt><dd class="ml-auto text-right">{{ image?.name ?? '—' }}</dd></div>
          <div class="flex gap-3">
            <dt class="text-muted-foreground">{{ size?.name ?? 'Size' }}</dt>
            <dd class="ml-auto font-mono">{{ size ? `${formatMoney(size.price.amount.amount, size.price.amount.currency)}/${size.price.unit === 'hour' ? 'h' : size.price.unit}` : '—' }}</dd>
          </div>
          <div v-if="ipv4 && form.ipv4" class="flex gap-3"><dt class="text-muted-foreground">Public IPv4</dt><dd class="ml-auto font-mono">{{ formatMoney(ipv4.price.amount.amount, ipv4.price.amount.currency) }}/{{ ipv4.price.unit === 'month' ? 'mo' : ipv4.price.unit }}</dd></div>
        </dl>
        <div class="rounded-2xl bg-muted p-4">
          <p class="text-[13px] text-muted-foreground">About a month ({{ estimate?.hours ?? 730 }} h)</p>
          <p class="font-mono text-2xl font-bold" :class="estimating ? 'opacity-60' : ''">{{ estimate?.monthly_total ? formatMoney(estimate.monthly_total.amount, estimate.monthly_total.currency) : '—' }}</p>
        </div>
        <p class="text-[13px] text-muted-foreground">
          Plus tax. {{ onboarding?.payment_model === 'postpaid' ? 'Billed on your monthly invoice.' : 'Charged hourly from your wallet.' }}
          Stopped machines are still charged; destroy a machine to stop its charges.
        </p>
        <Button class="h-11" :disabled="busy || !ready || !form.size || !form.image" @click="create">
          <Check v-if="!busy" class="size-4" aria-hidden="true" />{{ busy ? 'Creating…' : 'Create machine' }}
        </Button>
        <p class="text-center text-[13px] text-muted-foreground">Ready in about a minute.</p>
      </aside>
    </div>
    <AddSshKeyDialog v-model:open="adding" :org="org" @added="keyAdded" />
  </div>
</template>
