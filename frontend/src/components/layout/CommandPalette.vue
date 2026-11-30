<script setup lang="ts">
import { useMagicKeys, whenever } from '@vueuse/core'
import { CornerDownLeft, LayoutGrid, LogOut, Search, ShieldCheck, Users } from 'lucide-vue-next'
import { DialogContent, DialogDescription, DialogOverlay, DialogPortal, DialogRoot, DialogTitle } from 'reka-ui'
import type { Component } from 'vue'
import { computed, nextTick, ref, watch } from 'vue'
import { useRouter } from 'vue-router'

import { useAuth } from '@/stores/auth'

interface Command { id: string; label: string; group: string; icon: Component; keywords?: string; run: () => unknown }

const open = defineModel<boolean>('open', { default: false })
const router = useRouter()
const auth = useAuth()

// Pages and actions that exist today; machines, IPs and invoices join as their slices land.
const commands = computed<Command[]>(() => [
  { id: 'dashboard', label: 'Dashboard', group: 'Go to', icon: LayoutGrid, keywords: 'home overview', run: () => router.push({ name: 'dashboard' }) },
  { id: 'team', label: 'Team', group: 'Go to', icon: Users, keywords: 'members invite roles people', run: () => router.push({ name: 'team' }) },
  { id: 'security', label: 'Security', group: 'Go to', icon: ShieldCheck, keywords: 'two-step 2fa mfa password passkey', run: () => router.push({ name: 'security' }) },
  { id: 'sign-out', label: 'Sign out', group: 'Account', icon: LogOut, run: async () => { await auth.signOut(); await router.push({ name: 'sign-in' }) } },
])

const query = ref('')
const active = ref(0)
const input = ref<HTMLInputElement | null>(null)

const results = computed(() => {
  const q = query.value.trim().toLowerCase()
  return q === '' ? commands.value : commands.value.filter((c) => `${c.label} ${c.keywords ?? ''}`.toLowerCase().includes(q))
})
const groups = computed(() => [...new Set(results.value.map((c) => c.group))].map((g) => ({ name: g, items: results.value.filter((c) => c.group === g) })))

const keys = useMagicKeys({ passive: false, onEventFired: (e) => { if ((e.metaKey || e.ctrlKey) && e.key === 'k') e.preventDefault() } })
whenever(() => keys['Meta+K']?.value || keys['Ctrl+K']?.value, () => { open.value = !open.value })

watch(open, async (isOpen) => {
  if (!isOpen) return
  query.value = ''
  active.value = 0
  await nextTick()
  input.value?.focus()
})
watch(query, () => { active.value = 0 })

function move(step: number): void {
  if (results.value.length) active.value = (active.value + step + results.value.length) % results.value.length
}
async function run(command?: Command): Promise<void> {
  if (!command) return
  open.value = false
  await command.run()
}
const indexOf = (c: Command) => results.value.indexOf(c)
</script>

<template>
  <DialogRoot v-model:open="open">
    <DialogPortal>
      <DialogOverlay class="fixed inset-0 z-50 bg-black/40" />
      <DialogContent class="fixed top-[15vh] left-1/2 z-50 w-[min(640px,calc(100vw-2rem))] -translate-x-1/2 overflow-hidden rounded-2xl border bg-popover text-popover-foreground shadow-xl">
        <DialogTitle class="sr-only">Command palette</DialogTitle>
        <DialogDescription class="sr-only">Search pages and actions. Use the arrow keys and Enter.</DialogDescription>
        <div class="flex items-center gap-3 border-b px-4">
          <Search class="size-4 text-muted-foreground" aria-hidden="true" />
          <input
            ref="input"
            v-model="query"
            role="combobox"
            aria-expanded="true"
            aria-controls="command-results"
            :aria-activedescendant="results[active] ? `command-${results[active]!.id}` : undefined"
            aria-label="Search pages and actions"
            placeholder="Search pages and actions…"
            class="h-13 flex-1 bg-transparent text-[15px] outline-none placeholder:text-muted-foreground"
            @keydown.down.prevent="move(1)"
            @keydown.up.prevent="move(-1)"
            @keydown.enter.prevent="run(results[active])"
          />
          <kbd class="rounded-md border px-1.5 font-mono text-xs text-muted-foreground">Esc</kbd>
        </div>
        <ul id="command-results" role="listbox" aria-label="Results" class="max-h-80 overflow-y-auto p-2">
          <li v-if="!results.length" class="px-3 py-8 text-center text-sm text-muted-foreground">Nothing matches "{{ query }}".</li>
          <template v-for="group in groups" :key="group.name">
            <li role="presentation" class="px-3 pt-2 pb-1 text-[11px] tracking-[0.08em] text-muted-foreground uppercase">{{ group.name }}</li>
            <li
              v-for="command in group.items"
              :id="`command-${command.id}`"
              :key="command.id"
              role="option"
              :aria-selected="indexOf(command) === active"
              class="flex cursor-pointer items-center gap-3 rounded-xl px-3 py-2.5 text-sm"
              :class="indexOf(command) === active ? 'bg-accent text-accent-foreground' : ''"
              @mousemove="active = indexOf(command)"
              @click="run(command)"
            >
              <component :is="command.icon" class="size-4" aria-hidden="true" />
              <span class="flex-1">{{ command.label }}</span>
              <CornerDownLeft v-if="indexOf(command) === active" class="size-3.5 opacity-60" aria-hidden="true" />
            </li>
          </template>
        </ul>
      </DialogContent>
    </DialogPortal>
  </DialogRoot>
</template>
