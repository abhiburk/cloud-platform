<script setup lang="ts">
import { Camera } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar'
import { Button } from '@/components/ui/button'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { useAuth } from '@/stores/auth'

/** Profile photo: optional; JPEG, PNG or WebP up to 2 MB, cropped to a square on the server. Initials otherwise. */
const auth = useAuth()
const input = ref<HTMLInputElement | null>(null)
const busy = ref(false)
const initials = computed(() => (auth.user?.name ?? '?').split(/\s+/).map((w) => w[0]).slice(0, 2).join('').toUpperCase())

async function upload(event: Event): Promise<void> {
  const file = (event.target as HTMLInputElement).files?.[0]
  if (!file) return
  busy.value = true
  try {
    const body = new FormData()
    body.append('photo', file)
    await api.post('/api/v1/me/avatar', body)
    await auth.fetchUser()
    toast.success('Photo updated')
  } catch (e) {
    toast.error(fieldErrors(e)?.photo ?? errorMessage(e))
  } finally {
    busy.value = false
    if (input.value) input.value.value = ''
  }
}
const removing = ref(false)
async function remove(): Promise<void> {
  busy.value = true
  try {
    await api.delete('/api/v1/me/avatar')
    await auth.fetchUser()
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="flex flex-wrap items-center gap-4">
    <Avatar class="size-16 rounded-2xl">
      <AvatarImage v-if="auth.user?.avatar_url" :src="auth.user.avatar_url" alt="" />
      <AvatarFallback class="rounded-2xl bg-secondary text-lg font-semibold text-secondary-foreground">{{ initials }}</AvatarFallback>
    </Avatar>
    <div class="flex flex-col gap-1.5">
      <div class="flex gap-2">
        <Button type="button" variant="outline" size="sm" :disabled="busy" @click="input?.click()"><Camera class="size-4" aria-hidden="true" />{{ auth.user?.avatar_url ? 'Change photo' : 'Add a photo' }}</Button>
        <Button v-if="auth.user?.avatar_url" type="button" variant="danger-ghost" size="sm" :disabled="busy" @click="removing = true">Remove</Button>
      </div>
      <p class="text-[12px] text-muted-foreground">Optional. JPEG, PNG or WebP, up to 2 MB.</p>
    </div>
    <input ref="input" type="file" accept="image/jpeg,image/png,image/webp" class="hidden" aria-label="Profile photo" @change="upload" />
    <ConfirmDialog v-model:open="removing" title="Remove your photo?" description="Your initials show instead until you upload another." confirm="Remove photo" destructive @confirmed="remove" />
  </div>
</template>
