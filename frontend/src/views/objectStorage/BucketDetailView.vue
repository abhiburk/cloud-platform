<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Archive, Eye, MoreHorizontal, Trash2 } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { toast } from 'vue-sonner'

import CountryFlag from '@/components/catalog/CountryFlag.vue'
import CopyButton from '@/components/compute/CopyButton.vue'
import StatusBadge from '@/components/compute/StatusBadge.vue'
import FormField from '@/components/forms/FormField.vue'
import CommandBlock from '@/components/layout/CommandBlock.vue'
import NoticeBox from '@/components/layout/NoticeBox.vue'
import RefreshButton from '@/components/layout/RefreshButton.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import SectionTabs from '@/components/layout/SectionTabs.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { Input } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/skeleton'
import { Switch } from '@/components/ui/switch'
import { errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { useSpend } from '@/lib/billing'
import { dateTimeText } from '@/lib/dates'
import { multiplyAmount } from '@/lib/money'
import { bucketsApi, policyText, sizeText, type BucketCredentials } from '@/lib/objectStorage'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/**
 * One bucket, laid out as a machine's page (docs/OBJECT_STORAGE.md): toolbar, side panel (connect, details, cost) and
 * tabs Access (endpoint, keys on request, S3 tools), Settings (quota, access, versioning), Billing.
 */
const auth = useAuth()
const route = useRoute()
const router = useRouter()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
const id = computed(() => String(route.params.bucket))
const canManage = computed(() => auth.can('resources.manage'))
const { data: bucket, error } = useQuery({
  queryKey: computed(() => ['bucket', org.value, id.value]),
  queryFn: () => bucketsApi.get(org.value, id.value),
  refetchInterval: (q) => (q.state.data?.busy ? 3000 : false),
})
const { data: options } = useQuery({ queryKey: computed(() => ['bucket-options', org.value]), queryFn: () => bucketsApi.options(org.value), staleTime: 60_000 })
const refresh = () => queries.invalidateQueries({ queryKey: ['bucket', org.value, id.value] })
const tabs = [{ key: 'access', label: 'Access' }, { key: 'settings', label: 'Settings' }, { key: 'billing', label: 'Billing' }] as const
const tab = computed(() => tabs.find((t) => t.key === route.params.tab)?.key ?? 'access')
const ready = computed(() => bucket.value?.status === 'ready')
async function copy(text: string): Promise<void> {
  await navigator.clipboard.writeText(text)
  toast.success('Copied')
}

// Access: the keys are asked for when shown, never kept in the page's cache.
const keys = ref<BucketCredentials | null>(null)
const keysBusy = ref(false)
async function showKeys(): Promise<void> {
  keysBusy.value = true
  try {
    keys.value = await bucketsApi.credentials(org.value, id.value)
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    keysBusy.value = false
  }
}
const endpoint = computed(() => bucket.value?.endpoint ?? 'https://s3.example.com')
const host = computed(() => endpoint.value.replace(/^https?:\/\//, ''))
const name = computed(() => bucket.value?.name ?? 'bucket')
const accessKey = computed(() => keys.value?.access_key ?? 'ACCESS_KEY')
const secretKey = computed(() => keys.value?.secret_key ?? 'SECRET_KEY')
const tools = computed(() => [
  { label: 'AWS CLI: save the keys (once)', command: `aws configure set aws_access_key_id ${accessKey.value}\naws configure set aws_secret_access_key ${secretKey.value}` },
  { label: 'AWS CLI: list, upload and download', command: `aws --endpoint-url ${endpoint.value} s3 ls s3://${name.value}\naws --endpoint-url ${endpoint.value} s3 cp ./backup.tar.gz s3://${name.value}/\naws --endpoint-url ${endpoint.value} s3 cp s3://${name.value}/backup.tar.gz ./` },
  { label: 's3cmd', command: `s3cmd --host=${host.value} --host-bucket=${host.value} --access_key=${accessKey.value} --secret_key=${secretKey.value} ls s3://${name.value}` },
  { label: 'rclone (rclone.conf)', command: `[${name.value}]\ntype = s3\nprovider = Other\nendpoint = ${endpoint.value}\naccess_key_id = ${accessKey.value}\nsecret_access_key = ${secretKey.value}` },
])

// Settings: quota, access, versioning, saved at once.
const form = ref({ quota: undefined as number | undefined, policy: 'private' as 'private' | 'public', versioning: false })
watch(bucket, (b) => { if (b) form.value = { quota: b.quota_gb ?? undefined, policy: b.policy, versioning: b.versioning } }, { immediate: true })
const errors = ref<FieldErrors>({})
const saving = ref(false)
async function save(): Promise<void> {
  saving.value = true
  errors.value = {}
  try {
    queries.setQueryData(['bucket', org.value, id.value], await bucketsApi.update(org.value, id.value, { quota_gb: form.value.quota || null, policy: form.value.policy, versioning: form.value.versioning }))
    toast.success('Bucket saved')
  } catch (e) {
    errors.value = fieldErrors(e) ?? { quota_gb: errorMessage(e) }
  } finally {
    saving.value = false
  }
}

// Cost: CloudBill's price per GB × what it holds; spend since the last invoice.
const { data: spend } = useSpend(computed(() => auth.organization?.id), computed(() => auth.can('billing.view')))
const spent = computed(() => spend.value?.resources.find((r) => r.kind === 'bucket' && r.id === id.value) ?? null)
const gb = computed(() => (bucket.value?.size_bytes ?? 0) / 1024 ** 3)
const price = computed(() => options.value?.price ?? null)
const perMonth = computed(() => (price.value?.per_gb_month ? multiplyAmount(price.value.per_gb_month.amount, 1) : null))
const monthNow = computed(() => (price.value?.per_gb_month ? (Number(price.value.per_gb_month.amount) * gb.value).toFixed(2) : null))

// Delete: typed name.
const deleteOpen = ref(false)
const confirmName = ref('')
const deleteError = ref('')
const deleting = ref(false)
async function remove(): Promise<void> {
  deleting.value = true
  deleteError.value = ''
  try {
    await bucketsApi.destroy(org.value, id.value, confirmName.value.trim())
    await queries.invalidateQueries({ queryKey: ['buckets', org.value] })
    toast.success(`Bucket ${bucket.value?.name} deleted`)
    await router.push({ name: 'buckets.index' })
  } catch (e) {
    deleteError.value = fieldErrors(e)?.confirm_name ?? errorMessage(e)
  } finally {
    deleting.value = false
  }
}
</script>

<template>
  <div class="flex flex-col gap-5">
    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!bucket" class="h-64 rounded-[22px]" />
    <template v-else>
      <div class="-mx-1 flex min-h-10 items-center gap-2 overflow-x-auto px-1 py-0.5">
        <RefreshButton class="ml-auto" :refresh="refresh" />
        <DropdownMenu v-if="canManage && bucket.status !== 'deleted'">
          <DropdownMenuTrigger as-child><Button variant="outline" size="icon" class="bg-card shadow-none" :aria-label="`Actions for ${bucket.name}`"><MoreHorizontal class="size-4" aria-hidden="true" /></Button></DropdownMenuTrigger>
          <DropdownMenuContent align="end" class="w-44">
            <DropdownMenuItem variant="destructive" @select="confirmName = ''; deleteError = ''; deleteOpen = true"><Trash2 class="size-4" aria-hidden="true" />Delete…</DropdownMenuItem>
          </DropdownMenuContent>
        </DropdownMenu>
      </div>
      <Alert v-if="bucket.status === 'failed'" variant="destructive"><AlertDescription>We couldn't create this bucket: {{ bucket.failure_message ?? 'the object store reported an error.' }} Nothing was charged.
        <RouterLink :to="{ name: 'buckets.create' }" class="font-semibold underline">Try again</RouterLink></AlertDescription></Alert>

      <div class="flex flex-wrap items-start gap-5">
        <aside class="min-w-0 flex-[1_1_300px] overflow-hidden rounded-[22px] border bg-card lg:max-w-[340px]">
          <div class="flex flex-col items-center gap-2.5 bg-muted px-6 py-6 text-center">
            <span class="flex size-14 items-center justify-center rounded-2xl bg-card text-primary"><Archive class="size-7" aria-hidden="true" /></span>
            <h1 class="max-w-full font-mono text-xl font-bold break-all">{{ bucket.name }}</h1>
            <StatusBadge :status="bucket.status" :busy="bucket.busy" />
          </div>
          <div class="flex flex-col gap-5 p-5 text-sm">
            <section v-if="ready" class="flex flex-col gap-3">
              <h2 class="text-[12px] font-bold tracking-wider text-muted-foreground uppercase">Connect</h2>
              <dl class="flex flex-col gap-3">
                <div><dt class="text-[12px] text-muted-foreground">S3 endpoint</dt>
                  <dd class="flex items-center gap-2"><code class="min-w-0 truncate font-mono font-medium">{{ bucket.endpoint ?? '—' }}</code><CopyButton v-if="bucket.endpoint" :text="bucket.endpoint" label="Copy endpoint" @copy="copy" /></dd></div>
                <div><dt class="text-[12px] text-muted-foreground">Bucket address</dt>
                  <dd class="flex items-center gap-2"><code class="min-w-0 truncate font-mono font-medium">{{ bucket.url ?? '—' }}</code><CopyButton v-if="bucket.url" :text="bucket.url" label="Copy address" @copy="copy" /></dd></div>
              </dl>
            </section>
            <section class="flex flex-col gap-3 border-t pt-4" :class="ready ? '' : 'border-t-0 pt-0'">
              <h2 class="text-[12px] font-bold tracking-wider text-muted-foreground uppercase">Details</h2>
              <div class="flex items-center gap-3"><CountryFlag :code="bucket.region.country_code" size="lg" /><div><p class="text-[12px] text-muted-foreground">Region</p><p class="font-medium">{{ bucket.region.name }}</p></div></div>
              <dl class="flex flex-col gap-3">
                <div><dt class="text-[12px] text-muted-foreground">Holds</dt><dd class="font-medium">{{ sizeText(bucket.size_bytes) }}{{ bucket.quota_gb ? ` of ${bucket.quota_gb} GB` : '' }}<span v-if="bucket.size_read_at" class="block text-[12px] text-muted-foreground">read {{ dateTimeText(bucket.size_read_at) }}</span></dd></div>
                <div class="grid grid-cols-2 gap-3">
                  <div><dt class="text-[12px] text-muted-foreground">Access</dt><dd class="font-medium">{{ policyText[bucket.policy] }}</dd></div>
                  <div><dt class="text-[12px] text-muted-foreground">Versioning</dt><dd class="font-medium">{{ bucket.versioning ? 'On' : 'Off' }}</dd></div>
                </div>
                <div><dt class="text-[12px] text-muted-foreground">ID</dt><dd class="flex items-center gap-2"><code class="min-w-0 truncate font-mono text-[13px] font-medium">{{ bucket.id }}</code><CopyButton :text="bucket.id" label="Copy ID" @copy="copy" /></dd></div>
                <div><dt class="text-[12px] text-muted-foreground">Created</dt><dd class="font-medium">{{ dateTimeText(bucket.created_at) }}</dd></div>
              </dl>
            </section>
            <section class="flex flex-col gap-3 border-t pt-4">
              <h2 class="text-[12px] font-bold tracking-wider text-muted-foreground uppercase">Cost</h2>
              <dl v-if="price" class="flex flex-col gap-3">
                <div><dt class="text-[12px] text-muted-foreground">Per GB stored</dt><dd class="font-mono font-medium">{{ formatMoney(price.per_gb_hour.amount, price.per_gb_hour.currency) }}/h<template v-if="perMonth"> · about {{ formatMoney(perMonth, price.per_gb_hour.currency) }}/mo</template></dd></div>
                <div v-if="monthNow"><dt class="text-[12px] text-muted-foreground">At what it holds now</dt><dd class="font-mono font-medium">about {{ formatMoney(monthNow, price.per_gb_hour.currency) }}/mo</dd></div>
                <div v-if="spent"><dt class="text-[12px] text-muted-foreground">Since last invoice</dt><dd class="font-mono font-medium">{{ formatMoney(spent.amount.amount, spent.amount.currency) }}</dd></div>
              </dl>
              <p v-else class="text-[13px] text-muted-foreground">Storage is free.</p>
            </section>
          </div>
        </aside>

        <main class="flex min-w-0 flex-[999_1_560px] flex-col gap-4">
          <SectionTabs :model-value="tab" label="Bucket sections" :options="tabs.map((t) => ({ value: t.key, label: t.label, to: { name: 'buckets.show', params: { bucket: bucket!.id, tab: t.key === 'access' ? undefined : t.key } } }))" />

          <div v-if="tab === 'access'" class="flex flex-col gap-4">
            <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
              <SectionHeader title="Keys" hint="Your organization's S3 keys: one pair for all its buckets in this cloud." />
              <NoticeBox>Keep the secret key private: anyone with it can read, change and delete your buckets' objects.</NoticeBox>
              <NoticeBox v-if="!ready">The keys are available once the bucket is ready.</NoticeBox>
              <template v-else-if="keys">
                <dl class="grid gap-3 sm:grid-cols-2">
                  <div><dt class="text-[12px] text-muted-foreground">Access key</dt><dd class="flex items-center gap-2"><code class="min-w-0 truncate font-mono text-[13px] font-medium">{{ keys.access_key }}</code><CopyButton :text="keys.access_key" label="Copy access key" @copy="copy" /></dd></div>
                  <div><dt class="text-[12px] text-muted-foreground">Secret key</dt><dd class="flex items-center gap-2"><code class="min-w-0 truncate font-mono text-[13px] font-medium">{{ keys.secret_key }}</code><CopyButton :text="keys.secret_key" label="Copy secret key" @copy="copy" /></dd></div>
                </dl>
              </template>
              <Button v-else-if="canManage" variant="outline" class="self-start" :disabled="keysBusy" @click="showKeys"><Eye class="size-4" aria-hidden="true" />Show keys</Button>
            </section>
            <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
              <SectionHeader title="Use it with S3 tools" :hint="keys ? 'Your keys are filled in below.' : 'Show the keys above to fill them in.'" />
              <div v-for="t in tools" :key="t.label" class="flex flex-col gap-1.5">
                <p class="text-sm font-medium">{{ t.label }}</p>
                <CommandBlock :command="t.command" :label="t.label" @copy="copy" />
              </div>
            </section>
          </div>

          <section v-else-if="tab === 'settings'" class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
            <SectionHeader title="Settings" hint="Changed at once." />
            <form class="flex max-w-lg flex-col gap-4" @submit.prevent="save">
              <FormField id="bucket-quota" label="Quota (GB)" optional :error="errors.quota_gb" hint="The most it may hold; empty for no limit.">
                <Input id="bucket-quota" v-model.number="form.quota" type="number" min="1" class="h-10 max-w-40" :disabled="!canManage || !ready" />
              </FormField>
              <label class="flex items-center justify-between gap-3 text-sm font-medium">Public read (anyone with a link can download its objects)<Switch :model-value="form.policy === 'public'" :disabled="!canManage || !ready" aria-label="Public read" @update:model-value="(v) => (form.policy = v ? 'public' : 'private')" /></label>
              <NoticeBox v-if="form.policy === 'public'">Anyone who knows an object's address can download it.</NoticeBox>
              <label class="flex items-center justify-between gap-3 text-sm font-medium">Versioning (keep earlier versions; they count toward what's stored)<Switch v-model="form.versioning" :disabled="!canManage || !ready" aria-label="Versioning" /></label>
              <Button v-if="canManage" type="submit" class="self-start" :disabled="saving || !ready">Save</Button>
            </form>
          </section>

          <section v-else class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
            <SectionHeader title="Billing" hint="Hourly, before tax: for what the bucket holds." />
            <p v-if="!price" class="text-sm text-muted-foreground">Storage is free: nothing is billed for buckets.</p>
            <dl v-else class="grid gap-3 text-sm sm:grid-cols-3">
              <div class="rounded-2xl bg-muted p-4"><dt class="text-[12px] text-muted-foreground">Per GB stored</dt><dd class="font-mono font-semibold">{{ formatMoney(price.per_gb_hour.amount, price.per_gb_hour.currency) }}/h</dd>
                <dd v-if="perMonth" class="text-[12px] text-muted-foreground">about {{ formatMoney(perMonth, price.per_gb_hour.currency) }} a month</dd></div>
              <div class="rounded-2xl bg-muted p-4"><dt class="text-[12px] text-muted-foreground">Holds now</dt><dd class="font-mono font-semibold">{{ sizeText(bucket.size_bytes) }}</dd>
                <dd v-if="monthNow" class="text-[12px] text-muted-foreground">about {{ formatMoney(monthNow, price.per_gb_hour.currency) }} a month</dd></div>
              <div class="rounded-2xl bg-muted p-4"><dt class="text-[12px] text-muted-foreground">Since last invoice</dt><dd class="font-mono font-semibold">{{ spent ? formatMoney(spent.amount.amount, spent.amount.currency) : '—' }}</dd></div>
            </dl>
            <p class="text-[13px] text-muted-foreground">Each hour is billed at what the bucket holds (read every hour). An empty bucket costs nothing; deleting it ends the charges.</p>
          </section>
        </main>
      </div>
    </template>

    <Dialog v-model:open="deleteOpen">
      <DialogContent class="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>Delete {{ bucket?.name }}?</DialogTitle>
          <DialogDescription>Charges for it stop.</DialogDescription>
        </DialogHeader>
        <NoticeBox>Only an empty bucket can be deleted: delete its objects first (for example aws s3 rm --recursive).</NoticeBox>
        <form class="flex flex-col gap-3" @submit.prevent="remove">
          <label for="confirm-bucket" class="text-sm">Type <span class="font-mono font-semibold">{{ bucket?.name }}</span> to confirm</label>
          <Input id="confirm-bucket" v-model="confirmName" class="h-10 font-mono" autocomplete="off" spellcheck="false" :aria-invalid="!!deleteError" />
          <p v-if="deleteError" class="text-sm font-medium text-destructive">{{ deleteError }}</p>
          <DialogFooter>
            <Button type="button" variant="outline" @click="deleteOpen = false">Cancel</Button>
            <Button type="submit" variant="destructive" :disabled="deleting || confirmName.trim() !== bucket?.name">Delete bucket</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  </div>
</template>
