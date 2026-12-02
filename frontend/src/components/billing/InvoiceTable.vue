<script setup lang="ts">
import { Download } from 'lucide-vue-next'
import { ref } from 'vue'
import { RouterLink } from 'vue-router'
import { toast } from 'vue-sonner'

import StatusBadge from '@/components/compute/StatusBadge.vue'
import { Button } from '@/components/ui/button'
import { errorMessage } from '@/lib/api'
import { billingApi, billingDate, documentKind, periodText, type Invoice } from '@/lib/billing'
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
    <table class="w-full min-w-[820px] text-sm">
      <thead class="border-b bg-muted/50 text-left text-[13px] text-muted-foreground">
        <tr>
          <th class="px-5 py-3 font-medium">Invoice</th><th class="px-3 py-3 font-medium">Period</th><th class="px-3 py-3 font-medium">Issued</th><th class="px-3 py-3 font-medium">Status</th>
          <th class="px-3 py-3 text-right font-medium">Before tax</th><th class="px-3 py-3 text-right font-medium">Tax</th><th class="px-3 py-3 text-right font-medium">Total</th><th class="px-5 py-3" />
        </tr>
      </thead>
      <tbody class="divide-y">
        <tr v-for="i in invoices" :key="i.id">
          <td class="px-5 py-3"><RouterLink :to="{ name: 'invoices.show', params: { invoice: i.id } }" class="font-mono font-semibold whitespace-nowrap hover:underline">{{ i.number ?? '—' }}</RouterLink>
            <p v-if="i.kind && documentKind[i.kind]" class="text-[12px] text-muted-foreground">{{ documentKind[i.kind] }}</p></td>
          <td class="px-3 py-3 whitespace-nowrap">{{ periodText(i.period, i.timezone) }}</td>
          <td class="px-3 py-3 whitespace-nowrap">{{ billingDate(i.issue_date, i.timezone) }}</td>
          <td class="px-3 py-3"><StatusBadge :status="i.status" />
            <p v-if="i.status === 'open' && i.due_date" class="mt-1 text-[12px] text-muted-foreground">due {{ billingDate(i.due_date, i.timezone) }}</p></td>
          <td class="px-3 py-3 text-right font-mono">{{ money(i.subtotal) }}</td>
          <td class="px-3 py-3 text-right font-mono">{{ money(i.tax_total) }}</td>
          <td class="px-3 py-3 text-right font-mono font-semibold">{{ money(i.total) }}</td>
          <td class="px-5 py-3">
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
