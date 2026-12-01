<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Laptop } from 'lucide-vue-next'
import { ref } from 'vue'
import { toast } from 'vue-sonner'

import SectionHeader from '@/components/layout/SectionHeader.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { errorMessage } from '@/lib/api'
import { dateTimeShort } from '@/lib/dates'
import { sessionsApi } from '@/lib/passkeys'

/** Where you are signed in; sign out of one device, or all but this one (e.g. after losing a phone). */
const queries = useQueryClient()
const { data: sessions } = useQuery({ queryKey: ['sessions'], queryFn: sessionsApi.list })
const busy = ref(false)
const confirmOpen = ref(false)
async function signOut(id: string | 'others'): Promise<void> {
  busy.value = true
  try {
    await sessionsApi.signOut(id)
    await queries.invalidateQueries({ queryKey: ['sessions'] })
    toast.success(id === 'others' ? 'Signed out everywhere else' : 'Signed out of that device')
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
    <SectionHeader title="Where you're signed in" hint="Browsers and devices with access to your account. Sign out of any you don't recognise.">
      <Button v-if="(sessions?.length ?? 0) > 1" variant="outline" size="sm" :disabled="busy" @click="confirmOpen = true">Sign out everywhere else</Button>
    </SectionHeader>
    <ul class="divide-y text-sm">
      <li v-for="s in sessions ?? []" :key="s.id" class="flex flex-wrap items-center gap-3 py-2.5">
        <Laptop class="size-5 text-muted-foreground" aria-hidden="true" />
        <span class="min-w-48 flex-1"><span class="block font-medium">{{ s.device }}<span v-if="s.current" class="ml-2 rounded-full bg-success px-2 py-0.5 text-[11px] font-semibold text-success-foreground">this browser</span></span>
          <span class="block font-mono text-[12px] text-muted-foreground">{{ s.ip ?? 'unknown address' }} · active {{ dateTimeShort(s.last_active_at) }}</span></span>
        <Button v-if="!s.current" variant="ghost" size="sm" :disabled="busy" @click="signOut(s.id)">Sign out</Button>
      </li>
    </ul>
    <ConfirmDialog v-model:open="confirmOpen" title="Sign out everywhere else?" description="Every other browser and device is signed out, including any that stayed signed in. This browser stays signed in." confirm="Sign out others" @confirmed="signOut('others')" />
  </section>
</template>
