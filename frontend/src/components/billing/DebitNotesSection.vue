<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { Download } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { toast } from 'vue-sonner'

import StatusBadge from '@/components/compute/StatusBadge.vue'
import { Button } from '@/components/ui/button'
import { errorMessage } from '@/lib/api'
import { billingApi, billingDate, type DebitNote } from '@/lib/billing'
import { daysOverdue } from '@/lib/dates'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/**
 * Debit notes: extra charges added to an invoice after it was issued, each payable by its own due date. Shown only
 * when the account has any; open ones first.
 */
const props = defineProps<{ org: string }>()
const auth = useAuth()
const { data } = useQuery({ queryKey: computed(() => ['debit-notes', props.org]), queryFn: () => billingApi.debitNotes(props.org), staleTime: 60_000 })
const notes = computed(() => [...(data.value ?? [])].sort((a, b) => Number(b.status === 'open') - Number(a.status === 'open')))
const due = (n: DebitNote) => n.status === 'open' && Number(n.amount_due.amount) > 0
const busy = ref('')
const money = (m: { amount: string; currency: string }) => formatMoney(m.amount, m.currency)

async function pay(n: DebitNote): Promise<void> {
  busy.value = `pay:${n.id}`
  try {
    window.location.assign((await billingApi.debitNotePayLink(props.org, n.id)).url)
  } catch (e) {
    toast.error(errorMessage(e))
    busy.value = ''
  }
}
async function pdf(n: DebitNote): Promise<void> {
  busy.value = `pdf:${n.id}`
  try {
    await billingApi.downloadDebitNotePdf(props.org, n.id, n.number ?? 'debit-note')
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    busy.value = ''
  }
}
</script>

<template>
  <section v-if="notes.length" class="rounded-[22px] border bg-card">
    <div class="border-b px-6 py-4">
      <h2 class="text-[17px] font-bold">Debit notes</h2>
      <p class="mt-0.5 text-[13px] text-muted-foreground">Charges added to an invoice after it was issued. Each is paid by its own due date.</p>
    </div>
    <div class="overflow-x-auto">
      <table class="list-table min-w-[720px]">
        <thead><tr><th>Debit note</th><th>Issued</th><th>Status</th><th class="text-right">Total</th><th /></tr></thead>
        <tbody>
          <tr v-for="n in notes" :key="n.id">
            <td>
              <span class="font-mono font-semibold whitespace-nowrap">{{ n.number ?? '—' }}</span>
              <p class="text-[12px] text-muted-foreground">
                <template v-if="n.invoice_number">on <RouterLink :to="{ name: 'invoices.show', params: { invoice: n.invoice_id } }" class="hover:underline">{{ n.invoice_number }}</RouterLink></template>
                <template v-if="n.reason"> · {{ n.reason }}</template>
              </p>
            </td>
            <td class="whitespace-nowrap">{{ billingDate(n.issue_date, n.timezone) }}</td>
            <td>
              <StatusBadge :status="n.status === 'open' ? 'open' : n.status" />
              <template v-if="due(n) && n.due_date">
                <p v-if="daysOverdue(n.due_date, n.timezone)" class="mt-1 text-[12px] font-semibold whitespace-nowrap text-destructive">overdue by {{ daysOverdue(n.due_date, n.timezone) }} {{ daysOverdue(n.due_date, n.timezone) === 1 ? 'day' : 'days' }}</p>
                <p v-else class="mt-1 text-[12px] text-muted-foreground">due {{ billingDate(n.due_date, n.timezone) }}</p>
              </template>
            </td>
            <td class="text-right font-mono font-semibold">{{ money(n.total) }}</td>
            <td>
              <div class="flex justify-end gap-2">
                <Button v-if="due(n) && auth.can('billing.manage')" size="sm" :disabled="busy === `pay:${n.id}`" @click="pay(n)">Pay {{ money(n.amount_due) }}</Button>
                <Button variant="outline" size="sm" :disabled="busy === `pdf:${n.id}`" :aria-label="`Download ${n.number ?? 'debit note'} as PDF`" @click="pdf(n)"><Download class="size-4" aria-hidden="true" />PDF</Button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
</template>
