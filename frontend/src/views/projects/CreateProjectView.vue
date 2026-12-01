<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { computed, ref } from 'vue'
import { useRouter } from 'vue-router'
import { toast } from 'vue-sonner'

import ProjectForm from '@/components/projects/ProjectForm.vue'
import { Button } from '@/components/ui/button'
import { errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { projectsApi, useProjects } from '@/lib/projects'
import { useAuth } from '@/stores/auth'

/** A new project; you start working in it. */
const auth = useAuth()
const router = useRouter()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
const { choose } = useProjects(org)
const form = ref({ name: '', description: '', purpose: null as string | null, icon: 'folder', color: 'teal' })
const errors = ref<FieldErrors>({})
const busy = ref(false)
async function create(): Promise<void> {
  busy.value = true
  errors.value = {}
  try {
    const project = await projectsApi.create(org.value, { ...form.value, name: form.value.name.trim(), description: form.value.description.trim() || null })
    await queries.invalidateQueries({ queryKey: ['projects', org.value] })
    await choose(project.id)
    toast.success(`Created ${project.name}`, { description: 'New machines, volumes and networks go into it.' })
    await router.push({ name: 'projects.show', params: { project: project.id } })
  } catch (e) {
    errors.value = fieldErrors(e) ?? {}
    if (!Object.keys(errors.value).length) toast.error(errorMessage(e))
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="mx-auto flex w-full max-w-3xl flex-col gap-6">
    <div>
      <h1 class="text-[26px] font-bold tracking-tight">New project</h1>
      <p class="mt-1 text-muted-foreground">A place for one product, client or environment. Your team sees every project; billing stays on one invoice.</p>
    </div>
    <form class="flex flex-col gap-5 rounded-[22px] border bg-card p-6" @submit.prevent="create">
      <ProjectForm v-model="form" :errors="errors" />
      <Button type="submit" class="h-11 self-start" :disabled="busy || !form.name.trim()">{{ busy ? 'Creating…' : 'Create project' }}</Button>
    </form>
  </div>
</template>
