<script setup lang="ts">
import { computed, onBeforeUnmount } from 'vue'

import { useCloudTasks } from '@/lib/tasks'
import { useAuth } from '@/stores/auth'

/** Watches the organization's cloud work; it shows in the toasts (bottom right): in progress, then done or failed. */
const auth = useAuth()
const { stop } = useCloudTasks(computed(() => auth.organization?.id))
onBeforeUnmount(stop)
</script>

<template>
  <span hidden />
</template>
