<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { CircleCheck, CircleX } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { useRoute } from 'vue-router'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/skeleton'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { dateTimeText } from '@/lib/dates'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/**
 * Closing the organization (owner only): allowed once nothing is left and nothing is due; it closes after a grace
 * period, cancellable until then. A remaining wallet balance is refunded by our team after closing.
 */
interface Money { amount: string; currency: string }
interface Closure { grace_days: number; closes_at: string | null; resources: number; due: { count: number; amount: Money } | null; wallet: Money | null; blockers: string[] }
const auth = useAuth()
const queries = useQueryClient()
const org = computed(() => auth.organization!)
const url = computed(() => `/api/v1/organizations/${org.value.id}/closure`)
const { data: closure, error } = useQuery({ queryKey: computed(() => ['closure', org.value.id]), queryFn: async () => (await api.get<{ data: Closure }>(url.value)).data.data })
const confirmName = ref('')
const failure = ref('')
const busy = ref(false)
async function done(next: Closure, message: string): Promise<void> {
  queries.setQueryData(['closure', org.value.id], next)
  await auth.fetchUser()
  toast.success(message)
}
async function close(): Promise<void> {
  busy.value = true
  failure.value = ''
  try {
    const next = (await api.post<{ data: Closure }>(url.value, { confirm_name: confirmName.value.trim() })).data.data
    await done(next, `${org.value.name} closes on ${dateTimeText(next.closes_at)}`)
  } catch (e) {
    failure.value = fieldErrors(e)?.confirm_name ?? errorMessage(e)
  } finally {
    busy.value = false
  }
}
async function cancel(): Promise<void> {
  busy.value = true
  try {
    await done((await api.delete<{ data: Closure }>(url.value)).data.data, `${org.value.name} stays open`)
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    busy.value = false
  }
}
const checks = computed(() => closure.value ? [
  { ok: closure.value.resources === 0, text: closure.value.resources === 0 ? 'No machines, volumes or networks left' : `${closure.value.resources} ${closure.value.resources === 1 ? 'resource' : 'resources'} left: destroy or delete them` },
  { ok: !closure.value.due?.count, text: closure.value.due?.count ? `${formatMoney(closure.value.due.amount.amount, closure.value.due.amount.currency)} due: pay it first` : 'Nothing due' },
] : [])
// Arrived from the "Cancel closing" button in the owner's email.
const route = useRoute()
const fromEmail = computed(() => route.query.closing as string | undefined)
</script>

<template>
  <section class="flex flex-col gap-5 rounded-[22px] border border-destructive/30 bg-card p-6">
    <SectionHeader title="Close organization" :hint="`Everyone loses access to ${org.name}. Invoices stay available from support for as long as the law requires.`" />
    <Alert v-if="fromEmail === 'cancelled'"><AlertDescription>Closing was cancelled: {{ org.name }} stays open, and everyone keeps their access.</AlertDescription></Alert>
    <Alert v-if="!auth.can('organization.transfer')"><AlertDescription>Only the owner can close the organization.</AlertDescription></Alert>
    <p v-else-if="error" class="text-sm text-destructive">{{ errorMessage(error) }}</p>
    <Skeleton v-else-if="!closure" class="h-40 rounded-2xl" />

    <template v-else-if="closure.closes_at">
      <Alert variant="destructive"><AlertDescription>{{ org.name }} closes on <strong>{{ dateTimeText(closure.closes_at) }}</strong>. Until then it works as usual, except that nothing new can be created.</AlertDescription></Alert>
      <Button variant="outline" class="self-start" :disabled="busy" @click="cancel">Keep {{ org.name }} open</Button>
    </template>

    <template v-else>
      <ul class="flex flex-col gap-2 text-sm">
        <li v-for="c in checks" :key="c.text" class="flex items-center gap-2"><component :is="c.ok ? CircleCheck : CircleX" class="size-4" :class="c.ok ? 'text-success-foreground' : 'text-destructive'" aria-hidden="true" />{{ c.text }}</li>
      </ul>
      <ol class="list-decimal space-y-1 pl-5 text-[13px] text-muted-foreground">
        <li>It closes {{ closure.grace_days }} days after you ask; you can cancel until then, and every member is told.</li>
        <li>Then all members and their API tokens are removed, and the billing account is closed.</li>
        <li v-if="closure.wallet && Number(closure.wallet.amount) > 0">The {{ formatMoney(closure.wallet.amount, closure.wallet.currency) }} left in the wallet is refunded by our team to the payments it came from.</li>
      </ol>
      <form v-if="!closure.blockers.length" class="flex flex-col gap-3 border-t pt-5" @submit.prevent="close">
        <FormField id="confirm-close" :label="`Type ${org.name} to confirm`" :error="failure"><Input id="confirm-close" v-model="confirmName" class="h-10" autocomplete="off" /></FormField>
        <Button type="submit" class="self-start bg-destructive text-white hover:bg-destructive/90" :disabled="busy || confirmName.trim() !== org.name">Close {{ org.name }}</Button>
      </form>
    </template>
  </section>
</template>
