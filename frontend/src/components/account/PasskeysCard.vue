<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { AxiosError } from 'axios'
import { Fingerprint, Trash2 } from 'lucide-vue-next'
import { ref } from 'vue'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import PasswordInput from '@/components/forms/PasswordInput.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { api, errorMessage } from '@/lib/api'
import { dateText, dateTimeText } from '@/lib/dates'
import { addPasskey, type Passkey, passkeysApi, passkeysSupported } from '@/lib/passkeys'

/** Passkeys: sign in with the device's lock (fingerprint, face, PIN) instead of a password. Adding or removing one asks for the password first. */
const queries = useQueryClient()
const { data: passkeys } = useQuery({ queryKey: ['passkeys'], queryFn: passkeysApi.list })
const supported = passkeysSupported()
const name = ref('')
const busy = ref(false)
const needsPassword = ref(false)
const password = ref('')
let retry: (() => Promise<void>) | null = null

async function guarded(action: () => Promise<void>): Promise<void> {
  busy.value = true
  try {
    await action()
  } catch (e) {
    if (e instanceof AxiosError && e.response?.status === 423) {
      retry = action
      needsPassword.value = true
    } else if (e instanceof DOMException) {
      toast.error(e.name === 'NotAllowedError' ? 'The passkey was not saved: the request was cancelled or timed out.' : e.message)
    } else {
      toast.error(errorMessage(e))
    }
  } finally {
    busy.value = false
  }
}
async function confirmPassword(): Promise<void> {
  await guarded(async () => {
    await api.post('/auth/user/confirm-password', { password: password.value })
    password.value = ''
    needsPassword.value = false
    const next = retry
    retry = null
    if (next) await next()
  })
}
const add = () => guarded(async () => {
  await addPasskey(name.value.trim() || 'Passkey')
  name.value = ''
  await queries.invalidateQueries({ queryKey: ['passkeys'] })
  toast.success('Passkey added', { description: 'Next time, choose "Sign in with a passkey".' })
})
const removing = ref<Passkey | null>(null)
const confirmOpen = ref(false)
const remove = () => guarded(async () => {
  if (!removing.value) return
  await passkeysApi.remove(removing.value.id)
  await queries.invalidateQueries({ queryKey: ['passkeys'] })
  toast.success(`Removed ${removing.value.name}`)
})
</script>

<template>
  <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
    <SectionHeader title="Passkeys" hint="Sign in with your fingerprint, face or device PIN instead of a password. Safer: nothing to steal or phish.">
      <span v-if="passkeys?.length" class="rounded-full bg-secondary px-3 py-1.5 text-[13px] font-semibold text-secondary-foreground">{{ passkeys.length }} saved</span>
    </SectionHeader>
    <ul v-if="passkeys?.length" class="divide-y text-sm">
      <li v-for="p in passkeys" :key="p.id" class="flex flex-wrap items-center gap-3 py-2.5">
        <Fingerprint class="size-5 text-primary" aria-hidden="true" />
        <span class="min-w-40 flex-1"><span class="block font-medium">{{ p.name }}</span>
          <span class="block text-[13px] text-muted-foreground">Added {{ dateText(p.created_at) }} · {{ p.last_used_at ? `last used ${dateTimeText(p.last_used_at)}` : 'not used yet' }}</span></span>
        <Button variant="ghost" size="sm" class="text-destructive hover:bg-destructive/10 hover:text-destructive" :aria-label="`Remove ${p.name}`" :disabled="busy" @click="removing = p; confirmOpen = true"><Trash2 class="size-4" aria-hidden="true" />Remove</Button>
      </li>
    </ul>
    <form v-if="needsPassword" class="flex flex-col gap-3" @submit.prevent="confirmPassword">
      <FormField id="passkey-password" label="Confirm your password" hint="Needed once before changing how you sign in.">
        <PasswordInput id="passkey-password" v-model="password" autocomplete="current-password" class="h-10" />
      </FormField>
      <Button type="submit" class="self-start" :disabled="busy || !password">Continue</Button>
    </form>
    <form v-else-if="supported" class="flex flex-col gap-1.5" @submit.prevent="add">
      <label for="passkey-name" class="text-sm font-medium">Name it</label>
      <div class="flex flex-wrap gap-3 sm:flex-nowrap">
        <Input id="passkey-name" v-model="name" class="h-10 min-w-0 flex-1" maxlength="60" placeholder="My laptop" aria-describedby="passkey-name-hint" />
        <Button type="submit" :disabled="busy"><Fingerprint class="size-4" aria-hidden="true" />{{ busy ? 'Waiting for your device…' : 'Add a passkey' }}</Button>
      </div>
      <p id="passkey-name-hint" class="text-[13px] text-muted-foreground">So you know which device it is, e.g. MacBook Touch ID.</p>
    </form>
    <p v-else class="text-sm text-muted-foreground">This browser can't make passkeys. Use a recent Chrome, Edge, Safari or Firefox.</p>
    <ConfirmDialog v-model:open="confirmOpen" :title="`Remove ${removing?.name ?? 'this passkey'}?`" description="You can no longer sign in with it. Your password and other passkeys keep working." confirm="Remove passkey" destructive @confirmed="remove" />
  </section>
</template>
