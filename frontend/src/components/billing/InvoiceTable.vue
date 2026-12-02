<script setup lang="ts">
import { Download } from 'lucide-vue-next'
import { ref } from 'vue'
import { RouterLink } from 'vue-router'
import { toast } from 'vue-sonner'

import StatusBadge from '@/components/compute/StatusBadge.vue'
import { Button } from '@/components/ui/button'
import { errorMessage } from '@/lib/api'
import { billingApi, billingDate, documentKind, periodText, type Invoice } from '@/lib/billing'
import { daysOverdue } from '@/lib/dates'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/** Invoices as a table: number, period, dates, status, amounts; PDF and Pay on each row. Used by Overview and Invoices. */
const props = defineProps<{ org: string; invoices: Invoice[] }>()
const auth = useAuth()
const busy = ref('')

async function pdf(i: Invoice): Promise<void> {
  busy.value = `pdf:${i.id}`
  try {
    await billingApi.downloadPdf(props.org, i.id, i.number ?? 'invoice')
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    busy.value = ''
  }
}
async function pay(i: Invoice): Promise<void> {
  busy.value = `pay:${i.id}`
  try {
    window.location.assign((await billingApi.payLink(props.org, i.id)).url)
  } catch (e) {
    toast.error(errorMessage(e))
    busy.value = ''
  }
}
const money = (m: { amount: string; currency: string }) => formatMoney(m.amount, m.currency)
</script>

<template>
  <div class="overflow-x-auto">
    <table class="list-table min-w-[820px]">
      <thead>
        <tr>
          <th>Invoice</th><th>Period</th><th>Issued</th><th>Status</th>
          <th class="text-right">Before tax</th><th class="text-right">Tax</th><th class="text-right">Total</th><th  />
        </tr>
      </thead>
      <tbody>
        <tr v-for="i in invoices" :key="i.id">
          <td><RouterLink :to="{ name: 'invoices.show', params: { invoice: i.id } }" class="font-mono font-semibold whitespace-nowrap hover:underline">{{ i.number ?? '—' }}</RouterLink>
            <p v-if="i.kind && documentKind[i.kind]" class="text-[12px] text-muted-foreground">{{ documentKind[i.kind] }}</p></td>
          <td class="whitespace-nowrap">{{ periodText(i.period, i.timezone) }}</td>
          <td class="whitespace-nowrap">{{ billingDate(i.issue_date, i.timezone) }}</td>
          <td><StatusBadge :status="i.status" />
            <template v-if="i.status === 'open' && i.due_date && Number(i.amount_due.amount) > 0">
              <p v-if="daysOverdue(i.due_date, i.timezone)" class="mt-1 text-[12px] font-semibold whitespace-nowrap text-destructive">overdue by {{ daysOverdue(i.due_date, i.timezone) }} {{ daysOverdue(i.due_date, i.timezone) === 1 ? 'day' : 'days' }}</p>
              <p v-else class="mt-1 text-[12px] text-muted-foreground">due {{ billingDate(i.due_date, i.timezone) }}</p>
            </template></td>
          <td class="text-right font-mono">{{ money(i.subtotal) }}</td>
          <td class="text-right font-mono">{{ money(i.tax_total) }}</td>
          <td class="text-right font-mono font-semibold">{{ money(i.total) }}</td>
          <td>
            <div class="flex justify-end gap-2">
              <Button v-if="i.status === 'open' && Number(i.amount_due.amount) > 0 && auth.can('billing.manage')" size="sm" :disabled="busy === `pay:${i.id}`" @click="pay(i)">Pay {{ money(i.amount_due) }}</Button>
              <Button variant="outline" size="sm" :disabled="busy === `pdf:${i.id}`" :aria-label="`Download ${i.number ?? 'invoice'} as PDF`" @click="pdf(i)"><Download class="size-4" aria-hidden="true" />PDF</Button>
            </div>
          </td>
        </tr>
      </tbody>
    </table>
  </div>
</template>
