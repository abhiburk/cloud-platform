<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { MoreHorizontal, Pencil, Plus, Star, Trash2 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import PhoneInput from '@/components/forms/PhoneInput.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { Input } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/skeleton'
import { Switch } from '@/components/ui/switch'
import { api, errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { useAuth } from '@/stores/auth'

/**
 * Billing contacts: who gets invoices, receipts and payment notices (CloudBill emails them). The primary contact always
 * does; others when "Billing emails" is on. Owners and billing members change them.
 */
interface Contact { id: string; name: string; email: string; phone: string | null; is_primary: boolean; billing_emails: boolean }
const props = defineProps<{ fallbackEmail: string | null }>()
const auth = useAuth()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
const canEdit = computed(() => auth.can('billing.details'))
const base = computed(() => `/api/v1/organizations/${org.value}/billing-contacts`)
const key = computed(() => ['billing-contacts', org.value])
const { data: contacts, error } = useQuery({ queryKey: key, queryFn: async () => (await api.get<{ data: Contact[] }>(base.value)).data.data })
const refresh = () => queries.invalidateQueries({ queryKey: key.value })
const receiving = computed(() => (contacts.value ?? []).filter((c) => c.billing_emails))

async function change(c: Contact, body: Partial<Contact>, done: string): Promise<void> {
  try {
    await api.patch(`${base.value}/${c.id}`, body)
    await refresh()
    toast.success(done)
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

// Add or edit, in one dialog.
const editing = ref<Contact | null>(null)
const open = ref(false)
const form = ref({ name: '', email: '', phone: null as string | null, billing_emails: true })
const phoneValid = ref(true)
const errors = ref<FieldErrors>({})
const busy = ref(false)
function edit(c: Contact | null): void {
  editing.value = c
  form.value = c ? { name: c.name, email: c.email, phone: c.phone, billing_emails: c.billing_emails } : { name: '', email: '', phone: null, billing_emails: true }
  errors.value = {}
  open.value = true
}
async function save(): Promise<void> {
  busy.value = true
  errors.value = {}
  try {
    const body = { name: form.value.name.trim(), email: form.value.email.trim(), phone: form.value.phone || null, billing_emails: form.value.billing_emails }
    if (editing.value) await api.patch(`${base.value}/${editing.value.id}`, editing.value.is_primary ? { ...body, billing_emails: undefined } : body)
    else await api.post(base.value, body)
    await refresh()
    open.value = false
    toast.success(editing.value ? 'Contact saved' : 'Contact added')
  } catch (e) {
    errors.value = fieldErrors(e) ?? {}
    if (!Object.keys(errors.value).length) toast.error(errorMessage(e))
  } finally {
    busy.value = false
  }
}

// The contact being removed stays set while the dialog closes, so confirming always knows which one.
const removing = ref<Contact | null>(null)
const removeOpen = ref(false)
function askRemove(c: Contact): void { removing.value = c; removeOpen.value = true }
async function remove(): Promise<void> {
  const c = removing.value
  if (!c) return
  try {
    await api.delete(`${base.value}/${c.id}`)
    await refresh()
    toast.success('Contact removed')
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
</script>

<template>
  <section class="flex flex-col gap-4 rounded-3xl border bg-card p-5 sm:p-8">
    <SectionHeader title="Billing contacts" hint="Who gets invoices, receipts and payment notices by email. The primary contact always does.">
      <Button v-if="canEdit" variant="outline" size="sm" @click="edit(null)"><Plus class="size-4" aria-hidden="true" />Add a contact</Button>
    </SectionHeader>
    <p v-if="error" class="text-sm text-destructive">{{ errorMessage(error) }}</p>
    <Skeleton v-else-if="!contacts" class="h-24 rounded-2xl" />
    <p v-else-if="!contacts.length" class="text-sm text-muted-foreground">No contacts yet: billing emails go to {{ props.fallbackEmail ?? 'the email above' }}.</p>
    <ul v-else class="divide-y">
      <li v-for="c in contacts" :key="c.id" class="flex flex-wrap items-center gap-3 py-3">
        <div class="min-w-0 flex-1">
          <p class="flex flex-wrap items-center gap-2 font-semibold">{{ c.name }}<span v-if="c.is_primary" class="rounded-full bg-secondary px-2 py-0.5 text-[11px] font-semibold text-secondary-foreground">Primary</span></p>
          <p class="truncate text-[13px] text-muted-foreground">{{ c.email }}<template v-if="c.phone"> · {{ c.phone }}</template></p>
        </div>
        <label class="flex items-center gap-2 text-[13px]" :title="c.is_primary ? 'The primary contact always gets billing emails' : undefined">
          <span class="text-muted-foreground">Billing emails</span>
          <Switch :model-value="c.billing_emails" :disabled="!canEdit || c.is_primary" @update:model-value="(v: boolean) => change(c, { billing_emails: v }, v ? `${c.name} gets billing emails` : `${c.name} no longer gets billing emails`)" />
        </label>
        <DropdownMenu v-if="canEdit">
          <DropdownMenuTrigger as-child><Button variant="ghost" size="icon" class="size-8" :aria-label="`Actions for ${c.name}`"><MoreHorizontal class="size-4" aria-hidden="true" /></Button></DropdownMenuTrigger>
          <DropdownMenuContent align="end" class="w-48">
            <DropdownMenuItem @select="edit(c)"><Pencil class="size-4" aria-hidden="true" />Edit</DropdownMenuItem>
            <DropdownMenuItem v-if="!c.is_primary" @select="change(c, { is_primary: true }, `${c.name} is the primary contact`)"><Star class="size-4" aria-hidden="true" />Make primary</DropdownMenuItem>
            <template v-if="!c.is_primary">
              <DropdownMenuSeparator />
              <DropdownMenuItem class="text-destructive focus:text-destructive" @select="askRemove(c)"><Trash2 class="size-4" aria-hidden="true" />Remove…</DropdownMenuItem>
            </template>
          </DropdownMenuContent>
        </DropdownMenu>
      </li>
    </ul>
    <p v-if="contacts?.length" class="text-[12px] text-muted-foreground">{{ receiving.length === 1 ? '1 contact gets' : `${receiving.length} contacts get` }} billing emails.</p>

    <Dialog v-model:open="open">
      <DialogContent class="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>{{ editing ? `Edit ${editing.name}` : 'Add a billing contact' }}</DialogTitle>
          <DialogDescription>Someone at {{ auth.organization?.name }} who should hear about invoices and payments. They don't need a sign-in.<template v-if="!editing && !contacts?.length"> The first contact is the primary one.</template></DialogDescription>
        </DialogHeader>
        <form class="flex flex-col gap-3.5" novalidate @submit.prevent="save">
          <FormField id="contact-name" label="Name" :error="errors.name"><Input id="contact-name" v-model="form.name" class="h-10" autocomplete="name" /></FormField>
          <FormField id="contact-email" label="Email" :error="errors.email"><Input id="contact-email" v-model="form.email" type="email" class="h-10" autocomplete="email" /></FormField>
          <FormField id="contact-phone" label="Phone" optional :error="errors.phone"><PhoneInput id="contact-phone" v-model="form.phone" v-model:valid="phoneValid" :default-country="auth.user?.country_code ?? 'IN'" :invalid="!!errors.phone" /></FormField>
          <label v-if="!editing?.is_primary" class="flex items-center justify-between gap-3 rounded-xl border p-3 text-sm">
            <span><span class="block font-semibold">Billing emails</span><span class="text-[13px] text-muted-foreground">Invoices, receipts and payment notices</span></span>
            <Switch v-model="form.billing_emails" />
          </label>
          <DialogFooter>
            <Button type="button" variant="outline" @click="open = false">Cancel</Button>
            <Button type="submit" :disabled="busy || !form.name.trim() || !form.email.trim() || !phoneValid">{{ busy ? 'Saving…' : editing ? 'Save' : 'Add contact' }}</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
    <ConfirmDialog v-model:open="removeOpen" :title="`Remove ${removing?.name}?`" description="They stop getting billing emails. Invoices already sent stay as they are." confirm="Remove contact" destructive @confirmed="remove" />
  </section>
</template>
