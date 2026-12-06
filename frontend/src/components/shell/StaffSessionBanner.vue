<script setup lang="ts">
import { TriangleAlert } from 'lucide-vue-next'
import { ref } from 'vue'

import { api } from '@/lib/api'
import { useAuth } from '@/stores/auth'

/**
 * While our staff are signed in as this customer (support, from the admin): who, and a way out. The person's own
 * security, payments and people are refused meanwhile (the API says so if tried).
 */
const auth = useAuth()
const ending = ref(false)

async function end(): Promise<void> {
  ending.value = true
  try {
    const { data } = await api.post<{ data: { redirect: string } }>('/api/v1/impersonation/end')
    window.location.assign(data.data.redirect)
  } catch {
    ending.value = false
  }
}
</script>

<template>
  <div v-if="auth.user?.impersonated_by" role="status" class="flex flex-wrap items-center gap-x-3 gap-y-2 rounded-2xl bg-warning px-4 py-3 text-sm text-warning-foreground">
    <TriangleAlert class="size-4 shrink-0" aria-hidden="true" />
    <span class="font-semibold">Staff session: {{ auth.user.impersonated_by.name }} is signed in as {{ auth.user.name }}.</span>
    <span>Their password, security, payments and people can't be changed here.</span>
    <button type="button" class="ml-auto rounded-[10px] border bg-card px-3 py-1.5 font-semibold text-foreground hover:bg-muted" :disabled="ending" @click="end">{{ ending ? 'Ending…' : 'End session' }}</button>
  </div>
</template>
