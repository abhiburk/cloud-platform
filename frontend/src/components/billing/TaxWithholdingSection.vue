<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { api, errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import type { InvoiceDetail } from '@/lib/billing'
import { dateText } from '@/lib/dates'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/**
 * Tax deducted at source (TDS, India): a business paying this invoice net of TDS records the amount here, and CloudBill
 * counts it toward the invoice; the Form 16A follows when it arrives. A suggestion only: the rate is the customer's call.
 */
const props = defineProps<{ invoice: InvoiceDetail }>()
const auth = useAuth()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
const statusText = { claimed: 'Waiting for Form 16A', certificate_received: 'Form 16A received', reversed: 'Reversed: owed again' }
const today = () => new Date().toISOString().slice(0, 10)
// 2 % of the amount before GST (section 194J, technical services): what most businesses deduct for cloud services.
const suggested = computed(() => (Math.round(Number(props.invoice.subtotal.amount) * 2) / 100).toFixed(2))

const open = ref(false)
const form = ref({ amount: '', section: '194J', deducted_on: today(), note: '' })
const errors = ref<FieldErrors>({})
const busy = ref(false)
function start(): void {
  form.value = { amount: suggested.value, section: '194J', deducted_on: today(), note: '' }
  errors.value = {}
  open.value = true
}
async function record(): Promise<void> {
  busy.value = true
  errors.value = {}
  try {
    await api.post(`/api/v1/organizations/${org.value}/invoices/${props.invoice.id}/tax-withholdings`, { ...form.value, note: form.value.note.trim() || null })
    await queries.invalidateQueries({ queryKey: ['invoice', org.value, props.invoice.id] })
    open.value = false
    toast.success('TDS recorded', { description: 'It counts toward this invoice; pay the rest as usual.' })
  } catch (e) {
    errors.value = fieldErrors(e) ?? {}
    if (!Object.keys(errors.value).length) toast.error(errorMessage(e))
  } finally {
    busy.value = false
  }
}

const certFor = ref<string | null>(null)
const cert = ref({ certificate_number: '', received_on: today() })
async function saveCertificate(): Promise<void> {
  busy.value = true
  errors.value = {}
  try {
    await api.post(`/api/v1/organizations/${org.value}/tax-withholdings/${certFor.value}/certificate`, cert.value)
    await queries.invalidateQueries({ queryKey: ['invoice', org.value, props.invoice.id] })
    certFor.value = null
    toast.success('Form 16A saved')
  } catch (e) {
    errors.value = fieldErrors(e) ?? {}
    if (!Object.keys(errors.value).length) toast.error(errorMessage(e))
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section v-if="invoice.tds_available || invoice.tax_withholdings.length" class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
    <SectionHeader title="Tax deducted at source (TDS)" hint="Paying net of TDS? Record what you deducted: it counts toward this invoice, and you pay the rest.">
      <Button v-if="invoice.tds_available && auth.can('billing.manage')" variant="outline" size="sm" @click="start">Record TDS</Button>
    </SectionHeader>
    <ul v-if="invoice.tax_withholdings.length" class="divide-y text-sm">
      <li v-for="w in invoice.tax_withholdings" :key="w.id" class="flex flex-wrap items-center gap-x-4 gap-y-1 py-3">
        <span class="font-mono font-semibold">{{ formatMoney(w.amount.amount, w.amount.currency) }}</span>
        <span class="text-muted-foreground">{{ w.section ? `Section ${w.section} · ` : '' }}deducted {{ dateText(w.deducted_on) }}</span>
        <span class="rounded-full px-2 py-0.5 text-[12px] font-semibold" :class="w.status === 'certificate_received' ? 'bg-success text-success-foreground' : w.status === 'reversed' ? 'bg-destructive/10 text-destructive' : 'bg-warning text-warning-foreground'">{{ statusText[w.status] }}</span>
        <span v-if="w.certificate_number" class="font-mono text-[13px] text-muted-foreground">{{ w.certificate_number }}</span>
        <Button v-if="w.status === 'claimed' && auth.can('billing.manage')" variant="outline" size="sm" class="ml-auto" @click="certFor = w.id; cert = { certificate_number: '', received_on: today() }; errors = {}">Add Form 16A</Button>
      </li>
    </ul>

    <Dialog v-model:open="open">
      <DialogContent class="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>Record TDS on {{ invoice.number }}</DialogTitle>
          <DialogDescription>The tax you deducted and deposited for us. Suggested: 2% of {{ formatMoney(invoice.subtotal.amount, invoice.currency) }} before GST (section 194J); use your finance team's rate.</DialogDescription>
        </DialogHeader>
        <form class="flex flex-col gap-3.5" novalidate @submit.prevent="record">
          <FormField id="tds-amount" :label="`Amount (${invoice.currency})`" :error="errors.amount"><Input id="tds-amount" v-model="form.amount" inputmode="decimal" class="h-10 font-mono" /></FormField>
          <div class="grid grid-cols-2 gap-3">
            <FormField id="tds-section" label="Section" optional :error="errors.section"><Input id="tds-section" v-model="form.section" class="h-10 font-mono" /></FormField>
            <FormField id="tds-date" label="Deducted on" :error="errors.deducted_on"><Input id="tds-date" v-model="form.deducted_on" type="date" class="h-10" :max="today()" /></FormField>
          </div>
          <FormField id="tds-note" label="Note" optional :error="errors.note"><Input id="tds-note" v-model="form.note" class="h-10" maxlength="500" /></FormField>
          <DialogFooter>
            <Button type="button" variant="outline" @click="open = false">Cancel</Button>
            <Button type="submit" :disabled="busy || !form.amount">{{ busy ? 'Saving…' : 'Record TDS' }}</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>

    <Dialog :open="!!certFor" @update:open="(v: boolean) => { if (!v) certFor = null }">
      <DialogContent class="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>Add Form 16A</DialogTitle>
          <DialogDescription>The TDS certificate for this deduction, from TRACES.</DialogDescription>
        </DialogHeader>
        <form class="flex flex-col gap-3.5" novalidate @submit.prevent="saveCertificate">
          <FormField id="cert-number" label="Certificate number" :error="errors.certificate_number"><Input id="cert-number" v-model="cert.certificate_number" class="h-10 font-mono" /></FormField>
          <FormField id="cert-date" label="Issued on" :error="errors.received_on"><Input id="cert-date" v-model="cert.received_on" type="date" class="h-10" :max="today()" /></FormField>
          <DialogFooter>
            <Button type="button" variant="outline" @click="certFor = null">Cancel</Button>
            <Button type="submit" :disabled="busy || !cert.certificate_number.trim()">Save</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  </section>
</template>
