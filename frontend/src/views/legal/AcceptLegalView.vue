<script setup lang="ts">
import { ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'

import { Button } from '@/components/ui/button'
import AuthLayout from '@/layouts/AuthLayout.vue'
import { api, errorMessage } from '@/lib/api'
import { useAuth } from '@/stores/auth'

/** Shown after sign-in when the operator publishes a version of a document that everyone must accept. */
const auth = useAuth()
const route = useRoute()
const router = useRouter()
const busy = ref(false)
const failure = ref('')

async function accept(): Promise<void> {
  busy.value = true
  failure.value = ''
  try {
    for (const doc of auth.user?.pending_legal ?? []) await api.post(`/api/v1/legal/${doc.id}/accept`)
    await auth.fetchUser()
    await router.replace(typeof route.query.redirect === 'string' && route.query.redirect.startsWith('/') ? route.query.redirect : '/')
  } catch (error) {
    failure.value = errorMessage(error)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <AuthLayout>
    <div class="flex flex-col gap-5">
      <div>
        <h1 class="text-2xl font-bold">We've updated our terms</h1>
        <p class="mt-1.5 text-sm text-muted-foreground">Please read and accept the new version to continue.</p>
      </div>
      <ul class="flex flex-col gap-2">
        <li v-for="doc in auth.user?.pending_legal ?? []" :key="doc.id" class="flex items-center justify-between gap-3 rounded-xl border px-4 py-3">
          <span class="font-medium">{{ doc.title }} <span class="font-mono text-xs text-muted-foreground">{{ doc.version }}</span></span>
          <a :href="`/legal/${doc.slug}`" target="_blank" rel="noopener" class="text-sm font-semibold text-primary hover:underline">Read</a>
        </li>
      </ul>
      <p v-if="failure" role="alert" class="text-sm font-medium text-destructive">{{ failure }}</p>
      <Button class="h-11" :disabled="busy" @click="accept">{{ busy ? 'Saving…' : 'I accept' }}</Button>
      <button type="button" class="text-sm text-muted-foreground hover:text-foreground" @click="auth.signOut().then(() => router.push({ name: 'sign-in' }))">Sign out</button>
    </div>
  </AuthLayout>
</template>
