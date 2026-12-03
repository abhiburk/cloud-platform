<script setup lang="ts">
import { Paperclip, X } from 'lucide-vue-next'
import { ref } from 'vue'

import { Button } from '@/components/ui/button'
import { fileSize } from '@/lib/support'

/** Up to five files (screenshots, logs, PDFs), 10 MB each: checked here too, so a mistake shows before sending. */
const files = defineModel<File[]>({ required: true })
const input = ref<HTMLInputElement | null>(null)
const error = ref('')
const allowed = /\.(png|jpe?g|gif|webp|pdf|txt|log|csv|json|zip)$/i
function picked(e: Event): void {
  error.value = ''
  const chosen = [...((e.target as HTMLInputElement).files ?? [])]
  const bad = chosen.find((f) => !allowed.test(f.name) || f.size > 10 * 1024 * 1024)
  if (bad) error.value = `${bad.name}: attach screenshots, PDFs, text or log files, or a zip, up to 10 MB each.`
  files.value = [...files.value, ...chosen.filter((f) => f !== bad && allowed.test(f.name) && f.size <= 10 * 1024 * 1024)].slice(0, 5)
  if (input.value) input.value.value = ''
}
</script>

<template>
  <div class="flex flex-col gap-2">
    <ul v-if="files.length" class="flex flex-wrap gap-2">
      <li v-for="(f, i) in files" :key="i" class="flex items-center gap-1.5 rounded-lg border bg-card px-2.5 py-1 text-[13px]">
        <span class="max-w-48 truncate">{{ f.name }}</span><span class="text-muted-foreground">{{ fileSize(f.size) }}</span>
        <button type="button" class="text-muted-foreground hover:text-foreground" :aria-label="`Remove ${f.name}`" @click="files = files.filter((_, j) => j !== i)"><X class="size-3.5" aria-hidden="true" /></button>
      </li>
    </ul>
    <div>
      <input ref="input" type="file" multiple class="sr-only" accept=".png,.jpg,.jpeg,.gif,.webp,.pdf,.txt,.log,.csv,.json,.zip" aria-label="Attach files" @change="picked" />
      <Button type="button" variant="outline" size="sm" :disabled="files.length >= 5" @click="input?.click()"><Paperclip class="size-4" aria-hidden="true" />Attach a file</Button>
    </div>
    <p v-if="error" class="text-[13px] text-destructive" role="alert">{{ error }}</p>
  </div>
</template>
