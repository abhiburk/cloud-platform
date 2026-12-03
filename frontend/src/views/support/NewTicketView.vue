<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { refDebounced } from '@vueuse/core'
import { computed, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import FilePicker from '@/components/support/FilePicker.vue'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Textarea } from '@/components/ui/textarea'
import { errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { ALL_LIVE, computeApi } from '@/lib/compute'
import { helpApi } from '@/lib/help'
import { categoryText, priorityText, supportApi, type TicketCategory, type TicketPriority } from '@/lib/support'
import { useAuth } from '@/stores/auth'

/** A new ticket: what it is about, which machine (or an invoice number), how urgent, what happened, files. */
const auth = useAuth()
const route = useRoute()
const router = useRouter()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
const hints: Record<TicketCategory, string> = { machines: 'Not starting, slow, access', network: 'IPs, ports, firewall', storage: 'Volumes, snapshots', billing: 'Invoices, wallet, tax', account: 'Team, sign-in', other: 'Anything else' }
const category = ref<TicketCategory>((route.query.category as TicketCategory) in hints ? (route.query.category as TicketCategory) : 'machines')
const priority = ref<TicketPriority>('normal')
const machine = ref(typeof route.query.machine === 'string' ? route.query.machine : 'none')
const reference = ref('')
const subject = ref(typeof route.query.subject === 'string' ? route.query.subject.slice(0, 150) : '')
const body = ref('')
const files = ref<File[]>([])
const errors = ref<FieldErrors>({})
const failure = ref('')
const busy = ref(false)
const aboutMachine = computed(() => ['machines', 'network', 'storage'].includes(category.value))
const { data: machines } = useQuery({ queryKey: computed(() => ['machines', org.value, 'support']), queryFn: () => computeApi.machines(org.value, ALL_LIVE), enabled: aboutMachine })
// The plan and its answer times, from the tickets list (cached with it).
const { data: list } = useQuery({ queryKey: computed(() => ['support-tickets', org.value, 'active', '']), queryFn: () => supportApi.tickets(org.value, 'active', '') })
const plan = computed(() => list.value?.plan ?? null)
// Guides that might answer it: by the subject's words once typed, else those for the category (piece 4).
const typed = refDebounced(subject, 400)
const { data: suggestions } = useQuery({ queryKey: computed(() => ['help-guides', 'suggest', category.value, typed.value]),
  queryFn: async () => (typed.value.trim().length >= 4 ? await helpApi.guides({ q: typed.value, limit: 4 }) : []).concat(await helpApi.guides({ category: category.value, limit: 4 })) })
const suggested = computed(() => [...new Map((suggestions.value ?? []).map((g) => [g.slug, g])).values()].slice(0, 4))
// Selected: the same 1px border plus a ring (drawn outside the layout), so choosing never moves anything.
const choice = (on: boolean) => (on ? 'border border-primary bg-accent ring-1 ring-primary' : 'border bg-card hover:bg-muted/50')

async function send(): Promise<void> {
  busy.value = true
  errors.value = {}
  failure.value = ''
  try {
    const t = await supportApi.open(org.value, { subject: subject.value.trim(), category: category.value, priority: priority.value, body: body.value.trim(),
      machine_id: aboutMachine.value && machine.value !== 'none' ? machine.value : null, reference: aboutMachine.value ? null : reference.value.trim() || null }, files.value)
    queries.invalidateQueries({ queryKey: ['support-tickets', org.value] })
    toast.success(`${t.number} sent`, { description: 'We\'ll answer here and by email.' })
    await router.push({ name: 'support.ticket', params: { ticket: t.id } })
  } catch (e) {
    const f = fieldErrors(e)
    if (f) errors.value = { ...f, files: Object.entries(f).find(([k]) => k.startsWith('files'))?.[1] ?? '' }
    else failure.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="flex flex-col gap-5">
    <h1 class="text-[26px] font-bold">New ticket</h1>
    <div class="flex flex-wrap items-start gap-5">
      <form class="flex min-w-0 flex-[999_1_560px] flex-col gap-5 rounded-[22px] border bg-card p-6" @submit.prevent="send">
        <p v-if="failure" class="text-sm text-destructive" role="alert">{{ failure }}</p>
        <fieldset class="flex flex-col gap-2.5">
          <legend class="mb-2.5 text-[15px] font-bold">What is it about?</legend>
          <div role="radiogroup" aria-label="Category" class="grid gap-2 [grid-template-columns:repeat(auto-fill,minmax(150px,1fr))]">
            <button v-for="(label, key) in categoryText" :key="key" type="button" role="radio" :aria-checked="category === key" class="flex flex-col items-start gap-0.5 rounded-2xl px-3.5 py-3 text-left" :class="choice(category === key)" @click="category = key">
              <span class="font-semibold">{{ label }}</span><span class="text-[12.5px] text-muted-foreground">{{ hints[key] }}</span>
            </button>
          </div>
        </fieldset>

        <FormField v-if="aboutMachine" id="ticket-machine" label="Which machine?" :error="errors.machine_id">
          <Select v-model="machine">
            <SelectTrigger id="ticket-machine" class="w-full data-[size=default]:h-10"><SelectValue /></SelectTrigger>
            <SelectContent>
              <SelectItem value="none">Not about one machine</SelectItem>
              <SelectItem v-for="m in machines?.data ?? []" :key="m.id" :value="m.id">{{ m.name }} · {{ m.region.name }}</SelectItem>
            </SelectContent>
          </Select>
        </FormField>
        <FormField v-else id="ticket-reference" :label="category === 'billing' ? 'Invoice or payment (optional)' : 'What it is about (optional)'" :error="errors.reference">
          <Input id="ticket-reference" v-model="reference" class="h-10" maxlength="120" :placeholder="category === 'billing' ? 'INV/26-27/00007' : ''" />
        </FormField>

        <FormField id="ticket-subject" label="Subject" :error="errors.subject">
          <Input id="ticket-subject" v-model="subject" class="h-10" maxlength="150" placeholder="Website down after reboot" />
        </FormField>

        <fieldset>
          <legend class="mb-2 text-sm font-semibold">How urgent?</legend>
          <div role="radiogroup" aria-label="Priority" class="inline-flex flex-wrap gap-1 rounded-xl bg-muted p-1">
            <button v-for="(label, key) in priorityText" :key="key" type="button" role="radio" :aria-checked="priority === key" class="rounded-[9px] px-3.5 py-2 text-sm font-semibold"
              :class="priority === key ? 'bg-card text-foreground shadow-sm' : 'text-muted-foreground'" @click="priority = key">{{ label }}</button>
          </div>
          <p class="mt-2 text-[13px] text-muted-foreground">High: something important doesn't work. Urgent: your service is down for your customers.</p>
        </fieldset>

        <FormField id="ticket-body" label="What happened?" :error="errors.body" hint="Never paste passwords or private keys: we never need them.">
          <Textarea id="ticket-body" v-model="body" rows="6" maxlength="10000" placeholder="What you see, since when, and what you have tried." />
        </FormField>
        <div class="flex flex-col gap-1.5">
          <p class="text-sm font-semibold">Screenshots or logs <span class="font-normal text-muted-foreground">(up to 5 files, 10 MB each)</span></p>
          <FilePicker v-model="files" />
          <p v-if="errors.files" class="text-[13px] text-destructive" role="alert">{{ errors.files }}</p>
        </div>
        <div class="flex justify-end gap-2">
          <Button type="button" variant="outline" @click="router.push({ name: 'support.tickets' })">Cancel</Button>
          <Button type="submit" :disabled="busy || subject.trim().length < 4 || body.trim().length < 10">{{ busy ? 'Sending…' : 'Send to support' }}</Button>
        </div>
      </form>

      <aside class="flex min-w-0 flex-[1_1_280px] flex-col gap-4">
        <section class="flex flex-col gap-2 rounded-[22px] border bg-card p-5">
          <h2 class="text-[15px] font-bold">What happens next</h2>
          <p class="text-sm leading-relaxed">We answer here, and email you when we do. Reply here any time; mark it resolved when it's sorted.</p>
          <template v-if="plan">
            <p class="text-sm text-muted-foreground">Your plan: <span class="font-semibold text-foreground">{{ plan.name }}</span>. First answer within:</p>
            <dl class="flex flex-col gap-1 text-sm">
              <div v-for="p in (['normal', 'high', 'urgent'] as const)" :key="p" class="flex justify-between gap-3" :class="priority === p || (p === 'normal' && priority === 'low') ? 'font-semibold' : ''">
                <dt>{{ p === 'normal' ? 'Low and normal' : priorityText[p] }}</dt><dd>{{ plan.answers[p] }}</dd></div>
            </dl>
            <RouterLink v-if="plan.name === 'Standard support'" :to="{ name: 'marketplace', query: { tab: 'services' } }" class="text-sm font-semibold text-primary hover:underline">Faster answers with a support plan</RouterLink>
          </template>
        </section>
        <section v-if="suggested.length" class="flex flex-col gap-2 rounded-[22px] border bg-card p-5">
          <h2 class="text-[15px] font-bold">These might help</h2>
          <RouterLink v-for="g in suggested" :key="g.slug" :to="{ name: 'support.guide', params: { guide: g.slug } }" target="_blank" class="flex flex-col rounded-lg py-1 hover:underline">
            <span class="text-sm font-semibold text-primary">{{ g.title }}</span><span class="text-[12.5px] text-muted-foreground">{{ g.summary }}</span>
          </RouterLink>
        </section>
      </aside>
    </div>
  </div>
</template>
