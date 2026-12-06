<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { Archive, Boxes, Download, FileSpreadsheet, HardDrive, Layers, LifeBuoy, Network as NetworkIcon, Receipt, Server } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { toast } from 'vue-sonner'

import InvoiceLineCells from '@/components/billing/InvoiceLineCells.vue'
import TaxWithholdingSection from '@/components/billing/TaxWithholdingSection.vue'
import StatusBadge from '@/components/compute/StatusBadge.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import RefreshButton from '@/components/layout/RefreshButton.vue'
import { errorMessage } from '@/lib/api'
import { billingApi, billingDate, partLabel, periodText, documentKind } from '@/lib/billing'
import { formatMoney } from '@/lib/onboarding'
import { daysOverdue } from '@/lib/dates'
import { useAuth } from '@/stores/auth'

/** One invoice: who, when, each line, tax per rate, how it was settled, credit notes; PDF and Pay now. */
const auth = useAuth()
const route = useRoute()
const org = computed(() => auth.organization!.id)
const id = computed(() => String(route.params.invoice))
const { data: invoice, error } = useQuery({ queryKey: computed(() => ['invoice', org.value, id.value]), queryFn: () => billingApi.invoice(org.value, id.value) })
const overdue = computed(() => invoice.value && invoice.value.status === 'open' && Number(invoice.value.amount_due.amount) > 0 ? daysOverdue(invoice.value.due_date, invoice.value.timezone) : 0)
const busy = ref('')
const m = (amount: string) => formatMoney(amount, invoice.value!.currency)
const nonZero = (amount: string) => Number(amount) !== 0

// A party's tax ID as CloudBill snapshots it: a string, or {type, value} ("GSTIN 27AAPFU0939F1ZV").
const taxLabels: Record<string, string> = { in_gstin: 'GSTIN', in_pan: 'PAN', eu_vat: 'VAT', gb_vat: 'VAT' }
function taxId(id: unknown): string {
  if (typeof id === 'string') return id
  const t = id as { type?: string; value?: string } | null
  return t?.value ? `${taxLabels[t.type ?? ''] ?? t.type?.toUpperCase() ?? ''} ${t.value}`.trim() : ''
}

// Charges by resource (default) or as the invoice lists them; the lines as CSV, money as written (never recomputed).
const view = ref<'resource' | 'lines'>('resource')
const kindIcon = { machine: Server, volume: HardDrive, network: NetworkIcon, service: LifeBuoy, kubernetes: Boxes, bucket: Archive, autoscale: Layers, other: Receipt }
const resources = computed(() => invoice.value?.groups.filter((g) => g.kind !== 'other').length ?? 0)
function csv(): void {
  const inv = invoice.value!
  const cell = (v: string | null | undefined) => `"${String(v ?? '').replace(/"/g, '""')}"`
  const rows = [['Project', 'Resource', 'Kind', 'Part', 'Description', 'Period start', 'Period end', 'Quantity', 'Rate', 'Amount', 'Discount', 'Tax', 'Total', 'Currency']]
  for (const g of inv.groups) {
    for (const n of g.lines) {
      const l = inv.lines[n]!
      rows.push([g.project?.name ?? '', g.kind === 'other' ? '' : (g.name ?? ''), g.kind, l.part ? (partLabel(l.part)) : '', l.description, l.period?.start ?? '', l.period?.end ?? '',
        l.quantity ?? '', l.unit_amount ?? '', l.amount, l.discount, l.tax, l.total, inv.currency])
    }
  }
  const blob = new Blob([rows.map((r) => r.map(cell).join(',')).join('\r\n')], { type: 'text/csv' })
  const a = Object.assign(document.createElement('a'), { href: URL.createObjectURL(blob), download: `${inv.number ?? 'invoice'}.csv` })
  a.click()
  URL.revokeObjectURL(a.href)
}

async function pdf(creditNote?: { id: string; number: string | null }): Promise<void> {
  busy.value = creditNote?.id ?? 'pdf'
  try {
    await billingApi.downloadPdf(org.value, id.value, creditNote?.number ?? invoice.value?.number ?? 'invoice', creditNote?.id)
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    busy.value = ''
  }
}
async function pay(): Promise<void> {
  busy.value = 'pay'
  try {
    window.location.assign((await billingApi.payLink(org.value, id.value)).url)
  } catch (e) {
    toast.error(errorMessage(e))
    busy.value = ''
  }
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }} <RouterLink :to="{ name: 'invoices.index' }" class="font-semibold underline">All invoices</RouterLink></AlertDescription></Alert>
    <Skeleton v-else-if="!invoice" class="h-96 rounded-[22px]" />
    <template v-else>
      <section class="flex flex-wrap items-center gap-4 rounded-[22px] border bg-card p-6">
        <div class="min-w-0 flex-1">
          <div class="flex flex-wrap items-center gap-3"><h1 class="font-mono text-2xl font-bold">{{ invoice.number }}</h1><StatusBadge :status="invoice.status" />
            <span v-if="invoice.kind && documentKind[invoice.kind]" class="rounded-full bg-secondary px-2.5 py-1 text-[12px] font-semibold text-secondary-foreground">{{ documentKind[invoice.kind] }}</span></div>
          <p class="mt-1 text-sm text-muted-foreground"><template v-if="invoice.period">{{ periodText(invoice.period, invoice.timezone) }} · </template>issued {{ billingDate(invoice.issue_date, invoice.timezone) }}<template v-if="invoice.status === 'open'"> · due {{ billingDate(invoice.due_date, invoice.timezone) }}<span v-if="overdue" class="font-semibold text-destructive"> · overdue by {{ overdue }} {{ overdue === 1 ? 'day' : 'days' }}</span></template><template v-if="invoice.paid_at"> · paid {{ billingDate(invoice.paid_at, invoice.timezone) }}</template></p>
        </div>
        <div class="text-right"><p class="text-[13px] text-muted-foreground">{{ invoice.status === 'open' ? 'Amount due' : 'Total' }}</p><p class="font-mono text-2xl font-bold">{{ m(invoice.status === 'open' ? invoice.amount_due.amount : invoice.total.amount) }}</p></div>
        <div class="flex gap-2">
          <RefreshButton />
          <Button v-if="invoice.status === 'open' && nonZero(invoice.amount_due.amount) && auth.can('billing.manage')" :disabled="busy === 'pay'" @click="pay">Pay now</Button>
          <Button variant="outline" :disabled="busy === 'pdf'" @click="pdf()"><Download class="size-4" aria-hidden="true" />PDF</Button>
        </div>
      </section>

      <div class="grid gap-4 md:grid-cols-2">
        <section class="flex flex-col gap-1 rounded-[22px] border bg-card p-6 text-sm">
          <p class="text-[13px] text-muted-foreground">From</p>
          <p class="font-semibold">{{ invoice.seller?.legal_name ?? '—' }}</p>
          <p v-if="invoice.seller?.address_line1" class="text-muted-foreground">{{ invoice.seller.address_line1 }}, {{ invoice.seller.city }}</p>
          <p v-if="invoice.seller?.tax_id" class="font-mono text-[13px]">{{ taxId(invoice.seller.tax_id) }}</p>
        </section>
        <section class="flex flex-col gap-1 rounded-[22px] border bg-card p-6 text-sm">
          <p class="text-[13px] text-muted-foreground">Bill to</p>
          <p class="font-semibold">{{ invoice.buyer?.legal_name ?? '—' }}</p>
          <p v-if="invoice.buyer?.address?.line1" class="text-muted-foreground">{{ invoice.buyer.address.line1 }}, {{ invoice.buyer.address.city }}</p>
          <p v-if="invoice.buyer?.tax_id" class="font-mono text-[13px]">{{ taxId(invoice.buyer.tax_id) }}</p>
        </section>
      </div>

      <section class="rounded-[22px] border bg-card">
        <div class="flex flex-wrap items-center gap-3 px-6 pt-6 pb-3">
          <div class="mr-auto"><SectionHeader title="Charges" :hint="`${invoice.lines.length} ${invoice.lines.length === 1 ? 'line' : 'lines'}${resources ? ` for ${resources} ${resources === 1 ? 'resource' : 'resources'}` : ''}`" /></div>
          <div role="group" aria-label="Show charges" class="flex rounded-xl bg-muted p-1">
            <button v-for="v in (['resource', 'lines'] as const)" :key="v" type="button" :aria-pressed="view === v" class="h-8 rounded-lg px-3 text-[13px] font-semibold"
              :class="view === v ? 'bg-card text-foreground shadow-sm' : 'text-muted-foreground hover:text-foreground'" @click="view = v">{{ v === 'resource' ? 'By resource' : 'All lines' }}</button>
          </div>
          <Button variant="outline" size="sm" @click="csv"><FileSpreadsheet class="size-4" aria-hidden="true" />CSV</Button>
        </div>
        <div class="overflow-x-auto">
          <table class="list-table min-w-[720px]">
            <thead>
              <tr><th>Description</th><th class="text-right">Quantity</th><th class="text-right">Rate</th><th class="text-right">Amount</th><th class="text-right">Tax</th><th class="text-right">Total</th></tr>
            </thead>
            <tbody v-if="view === 'lines'" class="divide-y">
              <tr v-for="(l, n) in invoice.lines" :key="n"><InvoiceLineCells :line="l" :timezone="invoice.timezone" :money="m" /></tr>
            </tbody>
            <tbody v-for="g in invoice.groups" v-else :key="g.key" class="border-b last:border-b-0">
              <!-- One resource: its name (opens it), project and total, then its lines (machine, IPv4, licence…). -->
              <tr class="bg-muted/30">
                <td  colspan="5">
                  <span class="flex flex-wrap items-center gap-2">
                    <component :is="kindIcon[g.kind]" class="size-4 text-primary" aria-hidden="true" />
                    <RouterLink v-if="g.project && g.kind === 'machine'" :to="{ name: 'virtual-machines.show', params: { virtualMachine: g.id } }" class="font-semibold hover:underline">{{ g.name }}</RouterLink>
                    <RouterLink v-else-if="g.project && g.kind === 'kubernetes' && g.id" :to="{ name: 'kubernetes.show', params: { cluster: g.id } }" class="font-semibold hover:underline">{{ g.name }}</RouterLink>
                    <RouterLink v-else-if="g.project && g.kind === 'network'" :to="{ name: 'networks.show', params: { network: g.id } }" class="font-semibold hover:underline">{{ g.name }}</RouterLink>
                    <span v-else class="font-semibold">{{ g.kind === 'other' ? 'Other charges' : g.name ?? 'A removed resource' }}</span>
                    <span v-if="g.kind !== 'other'" class="text-[12px] text-muted-foreground capitalize">{{ g.kind }}</span>
                    <span v-if="g.project" class="rounded-full bg-secondary px-2 py-0.5 text-[11px] font-semibold text-secondary-foreground">{{ g.project.name }}</span>
                  </span>
                </td>
                <td class="text-right font-mono font-semibold">{{ m(g.total) }}</td>
              </tr>
              <tr v-for="n in g.lines" :key="n"><InvoiceLineCells :line="invoice.lines[n]!" :timezone="invoice.timezone" :money="m" indent /></tr>
            </tbody>
          </table>
        </div>
        <dl class="ml-auto flex max-w-sm flex-col gap-2 p-6 text-sm">
          <div class="flex"><dt class="text-muted-foreground">Before tax</dt><dd class="ml-auto font-mono">{{ m(invoice.subtotal.amount) }}</dd></div>
          <div v-if="nonZero(invoice.discount_total.amount)" class="flex"><dt class="text-muted-foreground">Discounts</dt><dd class="ml-auto font-mono">−{{ m(invoice.discount_total.amount) }}</dd></div>
          <div v-for="t in invoice.taxes" :key="t.name" class="flex"><dt class="text-muted-foreground">{{ t.name }} <span class="text-[12px]">on {{ m(t.taxable) }}</span></dt><dd class="ml-auto font-mono">{{ m(t.amount) }}</dd></div>
          <div v-if="!invoice.taxes.length" class="flex"><dt class="text-muted-foreground">Tax</dt><dd class="ml-auto font-mono">{{ m(invoice.tax_total.amount) }}</dd></div>
          <div class="flex border-t pt-2 font-semibold"><dt>Total</dt><dd class="ml-auto font-mono">{{ m(invoice.total.amount) }}</dd></div>
          <div v-if="nonZero(invoice.promotional_credit.amount)" class="flex"><dt class="text-muted-foreground">Promotional credit</dt><dd class="ml-auto font-mono">−{{ m(invoice.promotional_credit.amount) }}</dd></div>
          <div v-if="nonZero(invoice.prepaid_settled.amount)" class="flex"><dt class="text-muted-foreground">Paid from wallet</dt><dd class="ml-auto font-mono">−{{ m(invoice.prepaid_settled.amount) }}</dd></div>
          <div v-if="nonZero(invoice.amount_paid.amount)" class="flex"><dt class="text-muted-foreground">Paid</dt><dd class="ml-auto font-mono">−{{ m(invoice.amount_paid.amount) }}</dd></div>
          <div v-if="nonZero(invoice.amount_credited.amount)" class="flex"><dt class="text-muted-foreground">Credited</dt><dd class="ml-auto font-mono">−{{ m(invoice.amount_credited.amount) }}</dd></div>
          <div class="flex border-t pt-2 font-semibold"><dt>Amount due</dt><dd class="ml-auto font-mono">{{ m(invoice.amount_due.amount) }}</dd></div>
        </dl>
      </section>

      <TaxWithholdingSection :invoice="invoice" />

      <section v-if="invoice.credit_notes.length" class="flex flex-col gap-2 rounded-[22px] border bg-card p-6">
        <SectionHeader title="Credit notes" hint="Corrections to this invoice." />
        <ul class="divide-y text-sm">
          <li v-for="c in invoice.credit_notes" :key="c.id" class="flex flex-wrap items-center gap-3 py-3">
            <span class="font-mono font-semibold">{{ c.number }}</span><span class="text-muted-foreground">{{ c.reason?.replace(/_/g, ' ') }}</span>
            <span class="ml-auto font-mono">{{ c.total ? m(c.total) : '' }}</span>
            <Button variant="outline" size="sm" :disabled="busy === c.id" @click="pdf(c)"><Download class="size-4" aria-hidden="true" />PDF</Button>
          </li>
        </ul>
      </section>
    </template>
  </div>
</template>
