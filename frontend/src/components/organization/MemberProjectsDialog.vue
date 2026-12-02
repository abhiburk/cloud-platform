<script setup lang="ts">
import { computed, ref, watch } from 'vue'

import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { useProjects } from '@/lib/projects'

/** Which projects a member works in: every project, or only the ones ticked. */
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{ org: string; name: string; allProjects: boolean; projectIds: string[]; busy?: boolean }>()
const emit = defineEmits<{ save: [all: boolean, ids: string[]] }>()
const { projects } = useProjects(computed(() => props.org))
const all = ref(true)
const picked = ref<string[]>([])
watch(open, (o) => {
  if (!o) return
  all.value = props.allProjects
  picked.value = [...props.projectIds]
}, { immediate: true })
function toggle(id: string, on: boolean): void {
  picked.value = on ? [...picked.value, id] : picked.value.filter((p) => p !== id)
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent class="sm:max-w-md">
      <DialogHeader>
        <DialogTitle>Projects for {{ name }}</DialogTitle>
        <DialogDescription>A member sees and works only in these projects. Owners, admins and billing members always see every project.</DialogDescription>
      </DialogHeader>
      <div role="radiogroup" aria-label="Projects" class="flex flex-col gap-2">
        <button v-for="o in [{ v: true, label: 'All projects', hint: 'Including ones created later.' }, { v: false, label: 'Only some projects', hint: 'Choose them below.' }]" :key="String(o.v)"
          type="button" role="radio" :aria-checked="all === o.v" class="flex items-start gap-3 rounded-xl border p-3 text-left transition-colors"
          :class="all === o.v ? 'border-primary bg-accent ring-1 ring-primary' : 'hover:bg-muted'" @click="all = o.v">
          <span class="mt-0.5 size-4 shrink-0 rounded-full border-2" :class="all === o.v ? 'border-[5px] border-primary' : 'border-muted-foreground/50'" aria-hidden="true" />
          <span><span class="block text-sm font-semibold">{{ o.label }}</span><span class="block text-[13px] text-muted-foreground">{{ o.hint }}</span></span>
        </button>
      </div>
      <ul v-if="!all" class="flex max-h-60 flex-col gap-1 overflow-y-auto">
        <li v-for="p in projects" :key="p.id">
          <label class="flex cursor-pointer items-center gap-3 rounded-lg px-2 py-2 text-sm hover:bg-muted">
            <Checkbox :model-value="picked.includes(p.id)" @update:model-value="(v) => toggle(p.id, v === true)" />{{ p.name }}
          </label>
        </li>
      </ul>
      <DialogFooter>
        <Button type="button" variant="outline" @click="open = false">Cancel</Button>
        <Button :disabled="busy || (!all && !picked.length)" @click="emit('save', all, all ? [] : picked)">{{ busy ? 'Saving…' : 'Save' }}</Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>
