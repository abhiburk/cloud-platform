<script setup lang="ts">
import { dateTimeShort, hourNow, timeText, todayText } from '@/lib/dates'
import { useQuery } from '@tanstack/vue-query'
import { Camera, CheckCircle2, CreditCard, KeyRound, Plus, Server, UserPlus, Users, X } from 'lucide-vue-next'
import { computed } from 'vue'
import { RouterLink } from 'vue-router'
import { toast } from 'vue-sonner'

import BillingSummaryCard from '@/components/billing/BillingSummaryCard.vue'
import CountryFlag from '@/components/catalog/CountryFlag.vue'
import ImageIcon from '@/components/catalog/ImageIcon.vue'
import StatusBadge from '@/components/compute/StatusBadge.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import { Button } from '@/components/ui/button'
import RefreshButton from '@/components/layout/RefreshButton.vue'
import { api, errorMessage } from '@/lib/api'
import { notificationsApi } from '@/lib/notifications'
import { onboardingApi } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

const auth = useAuth()
const org = computed(() => auth.organization!)
const firstName = computed(() => auth.user?.name.split(' ')[0] ?? '')
const greeting = computed(() => {
  const hour = hourNow()
  return hour < 12 ? 'Good morning' : hour < 17 ? 'Good afternoon' : 'Good evening'
})

const { data: onboarding } = useQuery({ queryKey: computed(() => ['onboarding', org.value.id]), queryFn: () => onboardingApi.state(org.value.id) })
const ready = computed(() => onboarding.value?.ready_for_service === true)
// Setup finished once stays finished: an empty wallet later shows the balance warning, not the setup steps.
const onboarded = computed(() => ready.value || onboarding.value?.onboarded === true)
const nextLabel = computed(() => ({
  billing_details: 'next: billing details', verification: 'next: verify your identity', verification_pending: 'identity check in review',
  add_funds: 'next: add funds', payment_method: 'next: save a card', approval: 'account in review', postpaid_rejected: 'next: choose prepaid',
  blocked: 'billing account on hold', checking: 'checking…', ready: 'ready',
} as Record<string, string>)[onboarding.value?.next ?? ''] ?? '')

// Balance comes from CloudBill (BalanceCard); spend and machines arrive with billing and compute. Nothing is invented.
const next = computed(() => [
  { icon: CreditCard, title: 'Set up billing', hint: 'Your billing profile, then a top-up or a saved card.', done: onboarded.value, to: '/onboarding' },
  { icon: Server, title: 'Create your first machine', hint: 'Ready in about a minute once billing is set.', done: (dash.value?.machines.count ?? 0) > 0, to: ready.value ? '/virtual-machines/create' : null },
  ...(auth.can('members.manage') ? [{ icon: Users, title: 'Invite your team', hint: 'Admins, billing and members.', done: false, to: '/team' }] : []),
])
// The resources (the portal's own counts; the project picked narrows them), then the latest notifications as activity.
interface Dashboard {
  machines: { count: number; stopped: number; vcpus: number; max_vcpus: number; max_machines: number }
  volumes: { count: number; gb: number; max_gb: number }
  networks: { count: number; regions: number; max: number }
  snapshots: { count: number; gb: number }
  latest_machines: { id: string; name: string; status: string; busy: boolean; size: string; region: string; country_code: string | null; public_ip: string | null; private_ip: string | null; image: { name: string; os_family: string; icon_url: string | null }; created_at: string }[]
}
const canSee = computed(() => auth.can('resources.view'))
const { data: dash } = useQuery({ queryKey: computed(() => ['dashboard', org.value.id, auth.organization?.id]), queryFn: async () => (await api.get<{ data: Dashboard }>(`/api/v1/organizations/${org.value.id}/dashboard`)).data.data, enabled: canSee, refetchInterval: (q) => (q.state.data?.latest_machines.some((m) => m.busy) ? 5000 : false) })
const { data: activity } = useQuery({ queryKey: computed(() => ['notifications', org.value.id, 'dashboard']), queryFn: () => notificationsApi.list(org.value.id, { per_page: 6 }) })
const tiles = computed(() => {
  const d = dash.value
  if (!d) return []
  return [
    { label: 'Machines', value: String(d.machines.count), note: d.machines.count ? `${d.machines.count - d.machines.stopped} running · ${d.machines.stopped} stopped` : 'None yet', to: '/virtual-machines' },
    { label: 'vCPUs in use', value: `${d.machines.vcpus} / ${d.machines.max_vcpus}`, note: 'Your organization\'s limit', to: '/virtual-machines' },
    { label: 'Volumes', value: String(d.volumes.count), note: `${d.volumes.gb.toLocaleString()} of ${d.volumes.max_gb.toLocaleString()} GB`, to: '/volumes' },
    { label: 'Networks', value: String(d.networks.count), note: d.networks.count ? `In ${d.networks.regions} region${d.networks.regions === 1 ? '' : 's'}` : 'Made with your first machine', to: '/networks' },
    { label: 'Snapshots', value: String(d.snapshots.count), note: d.snapshots.count ? `${d.snapshots.gb.toLocaleString()} GB kept` : 'Copies to go back to', to: '/snapshots' },
  ]
})
const now = new Date().toISOString()
const quick = [
  { label: 'Take a snapshot', icon: Camera, to: { name: 'snapshots.index', query: { take: '1' } } },
  { label: 'Add an SSH key', icon: KeyRound, to: { name: 'ssh-keys.index', query: { add: '1' } } },
  { label: 'Invite a teammate', icon: UserPlus, to: { name: 'team' } },
]
const doneCount = computed(() => next.value.filter((s) => s.done).length)

// Get started sits on top until the user closes it; closing it is remembered on their account (every device).
const showGettingStarted = computed(() => auth.user?.preferences?.hide_getting_started !== true)
async function hideGettingStarted(): Promise<void> {
  try {
    await api.patch('/api/v1/me', { preferences: { hide_getting_started: true } })
    await auth.fetchUser()
    toast('Get started is hidden', { description: 'Setup and your first machine are always in the menu.' })
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
</script>

<template>
  <div class="flex flex-col gap-5">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div>
        <p class="text-[13px] text-muted-foreground">{{ todayText() }} · {{ timeText(now) }}</p>
        <h1 class="mt-1 text-[26px] font-bold tracking-tight">{{ greeting }}, {{ firstName }}</h1>
      </div>
      <div class="flex items-center gap-2">
        <RefreshButton />
        <Button v-if="auth.can('resources.manage') && ready" as-child><RouterLink to="/virtual-machines/create"><Plus class="size-4" aria-hidden="true" />New machine</RouterLink></Button>
      </div>
    </div>

    <section v-if="showGettingStarted" class="relative rounded-[22px] border bg-card p-6">
      <SectionHeader title="Get started" :hint="ready ? 'Your account is ready for service.' : 'A few steps to your first machine.'">
        <span class="flex items-center gap-2">
          <span class="rounded-full px-3 py-1.5 text-[13px] font-semibold whitespace-nowrap" :class="ready ? 'bg-success text-success-foreground' : 'bg-secondary text-secondary-foreground'">
            {{ ready ? '✓ Ready for service' : `${doneCount} of ${next.length} done` }}
          </span>
          <Button variant="ghost" size="icon" class="size-8" aria-label="Hide Get started for good" title="Hide for good" @click="hideGettingStarted"><X class="size-4" aria-hidden="true" /></Button>
        </span>
      </SectionHeader>
      <div class="mt-4 grid gap-3 md:grid-cols-3">
        <component :is="step.to && !step.done ? RouterLink : 'div'" v-for="step in next" :key="step.title" :to="step.to ?? undefined" class="flex items-start gap-3 rounded-2xl bg-muted p-4" :class="step.to && !step.done ? 'hover:bg-accent' : ''">
          <span class="flex size-10 shrink-0 items-center justify-center rounded-xl" :class="step.done ? 'bg-success text-success-foreground' : 'bg-secondary text-primary'">
            <CheckCircle2 v-if="step.done" class="size-5" aria-hidden="true" /><component :is="step.icon" v-else class="size-5" aria-hidden="true" />
          </span>
          <span>
            <span class="block text-sm font-semibold">{{ step.title }}</span>
            <span class="block text-[13px] text-muted-foreground">{{ step.hint }}</span>
          </span>
        </component>
      </div>
    </section>

    <section v-if="onboarding && !onboarded" class="flex flex-wrap items-center gap-4 rounded-[22px] border border-primary/25 bg-accent p-5">
      <div class="min-w-64 flex-1">
        <h2 class="text-[17px] font-bold">Finish setting up to launch machines</h2>
        <p class="mt-0.5 text-[13px] text-muted-foreground">{{ org.name }} · {{ nextLabel }}</p>
      </div>
      <Button as-child><RouterLink :to="{ name: 'onboarding' }">Continue setup</RouterLink></Button>
    </section>

    <!-- Five tiles: what the organization (or the project picked) has, against its limits. -->
    <div v-if="tiles.length" class="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-5">
      <RouterLink v-for="t in tiles" :key="t.label" :to="t.to" class="flex flex-col gap-1 rounded-[20px] border bg-card p-4 hover:border-primary/40 sm:p-5">
        <span class="text-[13px] text-muted-foreground">{{ t.label }}</span>
        <span class="font-mono text-2xl font-bold">{{ t.value }}</span>
        <span class="text-[12.5px] text-muted-foreground">{{ t.note }}</span>
      </RouterLink>
    </div>

    <div class="flex flex-wrap items-start gap-5">
      <div class="flex min-w-0 flex-[999_1_560px] flex-col gap-5">
        <section v-if="dash" class="flex flex-col gap-1 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Machines" :hint="dash.machines.count > dash.latest_machines.length ? 'The newest five.' : undefined"><RouterLink to="/virtual-machines" class="text-[13px] font-semibold text-primary hover:underline">All machines</RouterLink></SectionHeader>
          <ul v-if="dash.latest_machines.length" class="mt-2 divide-y">
            <li v-for="m in dash.latest_machines" :key="m.id" class="flex items-center gap-3 py-3">
              <ImageIcon :image="m.image" size="sm" />
              <RouterLink :to="{ name: 'virtual-machines.show', params: { virtualMachine: m.id } }" class="min-w-0 flex-1">
                <span class="block truncate font-mono text-sm font-semibold hover:underline">{{ m.name }}</span>
                <span class="flex min-w-0 items-center gap-1.5 text-[12.5px] text-muted-foreground"><span class="truncate">{{ m.size }} ·</span><CountryFlag :code="m.country_code" size="sm" /><span class="truncate">{{ m.region }}<template v-if="m.public_ip ?? m.private_ip"> · {{ m.public_ip ?? m.private_ip }}</template></span></span>
              </RouterLink>
              <StatusBadge :status="m.status" :busy="m.busy" />
            </li>
          </ul>
          <div v-else class="mt-2 flex flex-col items-start gap-3 text-sm text-muted-foreground">
            <p>No machines yet.</p>
            <Button v-if="auth.can('resources.manage') && ready" as-child variant="outline" class="bg-card shadow-none"><RouterLink to="/virtual-machines/create"><Plus class="size-4" aria-hidden="true" />Create your first machine</RouterLink></Button>
          </div>
        </section>

        <section class="flex flex-col gap-1 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Recent activity"><RouterLink to="/notifications" class="text-[13px] font-semibold text-primary hover:underline">All notifications</RouterLink></SectionHeader>
          <ul v-if="activity?.data.length" class="mt-2 divide-y">
            <li v-for="n in activity.data" :key="n.id" class="flex gap-3 py-2.5 text-sm">
              <span class="w-28 shrink-0 text-[12.5px] text-muted-foreground">{{ dateTimeShort(n.created_at) }}</span>
              <component :is="n.link ? RouterLink : 'span'" :to="n.link ?? undefined" class="min-w-0 flex-1" :class="n.link ? 'hover:underline' : ''"><span class="block font-medium">{{ n.title }}</span><span class="block truncate text-[12.5px] text-muted-foreground">{{ n.body }}</span></component>
            </li>
          </ul>
          <p v-else class="mt-2 text-sm text-muted-foreground">Nothing yet: what happens to your machines, billing and team shows here.</p>
        </section>
      </div>

      <!-- Phones: billing comes before the machine list. -->
      <div class="flex min-w-0 flex-[1_1_320px] flex-col gap-5 max-lg:order-first">
        <BillingSummaryCard v-if="onboarding?.set_up && auth.can('billing.view')" :org="org.id" />
        <section v-if="auth.can('resources.manage')" class="flex flex-col gap-1 rounded-[22px] border bg-card p-6">
          <h2 class="mb-2 text-[17px] font-bold">Quick actions</h2>
          <RouterLink v-for="a in quick" :key="a.label" :to="a.to" class="flex items-center gap-3 rounded-xl px-2 py-2 text-sm font-semibold hover:bg-muted"><component :is="a.icon" class="size-4 text-primary" aria-hidden="true" />{{ a.label }}</RouterLink>
        </section>
      </div>
    </div>
  </div>
</template>
