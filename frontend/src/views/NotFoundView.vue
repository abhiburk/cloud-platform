<script setup lang="ts">
import { RouterLink } from 'vue-router'
</script>

<template>
  <div class="flex min-h-svh flex-col items-center justify-center gap-3 bg-background p-6 text-center">
    <p class="font-mono text-sm text-muted-foreground">404</p>
    <h1 class="text-2xl font-bold">We couldn't find that page</h1>
    <RouterLink to="/" class="font-semibold text-primary hover:underline">Go to the dashboard</RouterLink>
  </div>
</template>
