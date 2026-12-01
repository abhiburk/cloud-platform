<script setup lang="ts">
import FormField from '@/components/forms/FormField.vue'
import ProjectIcon from '@/components/projects/ProjectIcon.vue'
import { Input } from '@/components/ui/input'
import { Textarea } from '@/components/ui/textarea'
import type { FieldErrors } from '@/lib/api'
import { PROJECT_COLORS, PROJECT_ICONS, PROJECT_PURPOSES } from '@/lib/projects'

/** Name, description, purpose, icon and colour of a project (create and settings). Every field spans the form. */
const form = defineModel<{ name: string; description: string; purpose: string | null; icon: string; color: string }>({ required: true })
defineProps<{ errors: FieldErrors; image?: string | null }>()
const choice = (on: boolean) => (on ? 'border-primary bg-accent ring-1 ring-primary' : 'bg-card hover:bg-muted')
</script>

<template>
  <div class="flex flex-col gap-5">
    <FormField id="project-name" label="Name" :error="errors.name">
      <Input id="project-name" v-model="form.name" class="h-10 w-full" maxlength="60" placeholder="Web shop" :aria-invalid="!!errors.name" />
    </FormField>
    <FormField id="project-description" label="Description" :optional="true" :error="errors.description">
      <Textarea id="project-description" v-model="form.description" rows="2" maxlength="500" class="w-full" placeholder="What runs here" />
    </FormField>
    <div class="flex flex-col gap-2">
      <p class="text-sm font-medium">Purpose <span class="font-normal text-muted-foreground">(optional)</span></p>
      <div role="radiogroup" aria-label="Purpose" class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
        <button v-for="(p, key) in PROJECT_PURPOSES" :key="key" type="button" role="radio" :aria-checked="form.purpose === key"
          class="rounded-xl border px-3 py-2.5 text-left" :class="choice(form.purpose === key)" @click="form.purpose = form.purpose === key ? null : key">
          <span class="block text-sm font-semibold">{{ p.label }}</span><span class="block text-[12px] text-muted-foreground">{{ p.hint }}</span>
        </button>
      </div>
    </div>
    <div class="flex flex-col gap-2">
      <p class="text-sm font-medium">Icon</p>
      <div role="radiogroup" aria-label="Icon" class="flex flex-wrap gap-2">
        <button v-for="i in PROJECT_ICONS" :key="i" type="button" role="radio" :aria-checked="form.icon === i" :aria-label="i.replace('-', ' ')"
          class="rounded-xl p-1" :class="form.icon === i ? 'ring-2 ring-primary' : 'hover:bg-muted'" @click="form.icon = i">
          <ProjectIcon :icon="i" :color="form.color" />
        </button>
      </div>
    </div>
    <div class="flex flex-col gap-2">
      <p class="text-sm font-medium">Colour</p>
      <div role="radiogroup" aria-label="Colour" class="flex flex-wrap gap-2">
        <button v-for="c in PROJECT_COLORS" :key="c" type="button" role="radio" :aria-checked="form.color === c" :aria-label="c"
          class="rounded-xl p-1" :class="form.color === c ? 'ring-2 ring-primary' : 'hover:bg-muted'" @click="form.color = c">
          <ProjectIcon :icon="form.icon" :color="c" size="sm" />
        </button>
      </div>
      <p v-if="image" class="text-[13px] text-muted-foreground">An uploaded image is shown instead of the icon.</p>
    </div>
  </div>
</template>
