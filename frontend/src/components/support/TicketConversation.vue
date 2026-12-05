<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { FileText } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { toast } from 'vue-sonner'

import FilePicker from '@/components/support/FilePicker.vue'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { Textarea } from '@/components/ui/textarea'
import { errorMessage, fieldErrors } from '@/lib/api'
import { dateTimeText } from '@/lib/dates'
import { categoryText, fileSize, priorityText, statusClass, statusText, supportApi } from '@/lib/support'

/** One ticket's conversation: your messages on the right, ours on the left, a reply box, and "Mark as resolved". */
const props = defineProps<{ org: string; id: string }>()
const queries = useQueryClient()
const { data: ticket, error } = useQuery({ queryKey: computed(() => ['support-ticket', props.org, props.id]), queryFn: () => supportApi.ticket(props.org, props.id), refetchInterval: 60_000 })
const body = ref('')
const files = ref<File[]>([])
const busy = ref(false)
const replyError = ref('')
/** "48 min", "3 h 10 min", "2 days" between two times. */
function took(from: string, to: string): string {
  const minutes = Math.max(1, Math.round((Date.parse(to) - Date.parse(from)) / 60000))
  if (minutes < 60) return `${minutes} min`
  if (minutes < 48 * 60) return `${Math.floor(minutes / 60)} h${minutes % 60 ? ` ${minutes % 60} min` : ''}`
  return `${Math.round(minutes / 1440)} days`
}
const refresh = async () => {
  await queries.invalidateQueries({ queryKey: ['support-ticket', props.org, props.id] })
  queries.invalidateQueries({ queryKey: ['support-tickets', props.org] })
}

async function send(): Promise<void> {
  if (!body.value.trim()) return
  busy.value = true
  replyError.value = ''
  try {
    await supportApi.reply(props.org, props.id, body.value.trim(), files.value)
    body.value = ''
    files.value = []
    await refresh()
  } catch (e) {
    const f = fieldErrors(e)
    replyError.value = f?.body ?? Object.entries(f ?? {}).find(([k]) => k.startsWith('files'))?.[1] ?? errorMessage(e)
  } finally {
    busy.value = false
  }
}

async function resolve(): Promise<void> {
  try {
    await supportApi.resolve(props.org, props.id)
    toast.success('Marked as resolved', { description: 'Reply any time to open it again.' })
    await refresh()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
</script>

<template>
  <section aria-label="Conversation" class="flex min-w-0 flex-col rounded-[22px] border bg-card">
    <p v-if="error" class="p-6 text-sm text-destructive">{{ errorMessage(error) }}</p>
    <Skeleton v-else-if="!ticket" class="m-6 h-64 rounded-2xl" />
    <template v-else>
      <header class="flex flex-wrap items-center gap-3 border-b px-6 py-5">
        <div class="min-w-0 flex-1">
          <h2 class="text-[19px] font-bold">{{ ticket.subject }}</h2>
          <p class="mt-0.5 text-[13px] text-muted-foreground">
            <span class="font-mono">{{ ticket.number }}</span> · {{ categoryText[ticket.category] }}
            <template v-if="ticket.about"> · <RouterLink v-if="ticket.about.type === 'machine' && ticket.about.id" :to="{ name: 'virtual-machines.show', params: { virtualMachine: ticket.about.id } }" class="text-primary hover:underline">{{ ticket.about.label }}</RouterLink><span v-else>{{ ticket.about.label }}</span></template>
            · {{ priorityText[ticket.priority] }} priority
          </p>
        </div>
        <span class="rounded-full px-2.5 py-1 text-[12.5px] font-semibold" :class="statusClass[ticket.status]">{{ statusText[ticket.status] }}</span>
      </header>
      <!-- Response target (§3): when we aim to answer, or how fast we first did. -->
      <p v-if="ticket.respond_by && ticket.status === 'open'" class="border-b bg-muted/40 px-6 py-2.5 text-[13px] text-muted-foreground">
        We aim to answer by <span class="font-semibold text-foreground">{{ dateTimeText(ticket.respond_by) }}</span><template v-if="ticket.target"> ({{ ticket.target.plan }}: {{ ticket.target.text }})</template>.</p>
      <p v-else-if="ticket.first_response_at" class="border-b bg-muted/40 px-6 py-2.5 text-[13px] text-muted-foreground">
        First answer in <span class="font-semibold text-foreground">{{ took(ticket.created_at, ticket.first_response_at) }}</span><template v-if="ticket.target"> (target: {{ ticket.target.text }})</template>.</p>
      <ol class="flex flex-1 flex-col gap-4 px-6 py-5">
        <li v-for="m in ticket.messages" :key="m.id" class="flex" :class="m.from === 'customer' ? 'justify-end' : ''">
          <div class="max-w-[85%] rounded-2xl px-4 py-3 sm:max-w-[78%]" :class="m.from === 'customer' ? 'rounded-br-sm bg-secondary' : 'rounded-bl-sm bg-muted'">
            <p class="mb-1 text-[12.5px] font-semibold text-foreground/80">{{ m.from === 'customer' ? m.author : `${m.author} (support)` }} · <span class="font-normal text-muted-foreground">{{ dateTimeText(m.created_at) }}</span></p>
            <!-- eslint-disable-next-line vue/no-v-html -- staff's Markdown, rendered by the server with HTML stripped and unsafe links removed -->
            <div v-if="m.body_html" class="guide-body text-[14.5px] leading-relaxed break-words" data-formatted v-html="m.body_html" />
            <p v-else class="text-[14.5px] leading-relaxed break-words whitespace-pre-line">{{ m.body }}</p>
            <ul v-if="m.attachments.length" class="mt-2 flex flex-wrap gap-2">
              <li v-for="a in m.attachments" :key="a.id">
                <a :href="supportApi.attachmentUrl(org, a.id)" class="inline-flex items-center gap-1.5 rounded-lg border bg-card px-2.5 py-1 text-[13px] hover:bg-muted"><FileText class="size-3.5" aria-hidden="true" />{{ a.name }} <span class="text-muted-foreground">{{ fileSize(a.size) }}</span></a>
              </li>
            </ul>
          </div>
        </li>
      </ol>
      <form class="flex flex-col gap-3 border-t px-6 pt-4 pb-5" @submit.prevent="send">
        <label :for="`reply-${id}`" class="text-[13px] font-semibold">{{ ticket.status === 'resolved' ? 'Reply to open it again' : 'Reply' }}</label>
        <Textarea :id="`reply-${id}`" v-model="body" rows="3" maxlength="10000" placeholder="Write a reply…" />
        <FilePicker v-model="files" />
        <p v-if="replyError" class="text-[13px] text-destructive" role="alert">{{ replyError }}</p>
        <div class="flex flex-wrap items-center justify-end gap-2">
          <Button v-if="ticket.status !== 'resolved'" type="button" variant="outline" class="border-primary text-primary hover:bg-secondary" @click="resolve">Mark as resolved</Button>
          <Button type="submit" :disabled="busy || !body.trim()">{{ busy ? 'Sending…' : 'Send' }}</Button>
        </div>
      </form>
    </template>
  </section>
</template>
